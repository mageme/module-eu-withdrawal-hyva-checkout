<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace Hyva\MageMeEUWithdrawalCheckout\Magewire\Checkout;

use Hyva\Checkout\Model\Magewire\Component\EvaluationInterface;
use Hyva\Checkout\Model\Magewire\Component\EvaluationResultFactory;
use Hyva\Checkout\Model\Magewire\Component\EvaluationResultInterface;
use Hyva\MageMeEUWithdrawalCheckout\Model\Waiver\RevokeOwed;
use MageMe\EUWithdrawal\Block\Checkout\WaiverStep as WaiverStepBlock;
use MageMe\EUWithdrawal\Model\ModuleConfig;
use MageMe\EUWithdrawal\Model\Security\ClientIp;
use MageMe\EUWithdrawal\Model\Waiver\WaiverConsentCheck;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventReader;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventWriter;
use MageMe\EUWithdrawal\Service\DigitalContentDetector;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Store\Model\ScopeInterface;
use Magewirephp\Magewire\Component;
use Magewirephp\Magewire\Features\SupportMagewireBackwardsCompatibility\HandleBackwardsCompatibility;
use Psr\Log\LoggerInterface;

/**
 * Hyva Checkout Magewire component for the digital-content waiver step
 * (Art. 16(m) Directive 2011/83/EU).
 *
 * Hyva's checkout navigator calls `evaluateCompletion()` before allowing the
 * step to advance — returning `createErrorMessageEvent()->asBlocking()` keeps
 * the customer on this step until both consent boxes are checked. On success it
 * records a genuine UI affirmation (EVT_AFFIRM) per digital quote item; the
 * place-order plugin `Plugin\Sales\WriteWaiverConsent` later promotes that
 * affirmation into the permanent consent record bound to the committed billing
 * jurisdiction.
 *
 * NOTE: Service deps use prefixed property names (`euDetector`, `euConsentCheck`,
 * etc.) to avoid colliding with Magewire `Component` base-class properties
 * (`$request`, `$response`, `$resolver`, `$loader`, `$redirect`, etc.).
 * Magewire's hydrators iterate every public property; we use protected to
 * keep injected services out of the wire-state payload.
 *
 * Public properties are client-writable, so `$items` is display state only:
 * the affirmation is always built from the current quote on the server.
 *
 * Runs as a native Magewire 3 component on Hyva Checkout 3, outside the v1bc layer.
 */
#[HandleBackwardsCompatibility(enabled: false)]
class WaiverStep extends Component implements EvaluationInterface
{
    /** @var bool Magewire wire:model state — both must be true to allow navigation. */
    public bool $consentExpress = false;

    /** @var bool Magewire wire:model state — both must be true to allow navigation. */
    public bool $lossAck = false;

    /** @var array<int, array{quote_item_id:int,sku:string,name:string,qty:float,consent_text:string,acknowledgment_text:string,waiver_text_hash:string,locale:string,jurisdiction:?string}> */
    public array $items = [];

    public string $locale = '';

    public ?string $jurisdiction = null;

    /** @var bool True when context hydration failed — renders a recoverable notice instead of a blank step. */
    public bool $loadError = false;

    /** @var array<string, string> An address change can switch the jurisdiction and with it the legal text. */
    protected $listeners = [
        'shipping_address_saved' => 'syncContext',
        'shipping_address_activated' => 'syncContext',
        'billing_address_saved' => 'syncContext',
        'billing_address_activated' => 'syncContext',
    ];

    /** @var bool Set once this request replaced the displayed context; a tick in the same request stays cleared. */
    protected bool $contextReplaced = false;

    protected CheckoutSession $euCheckoutSession;
    protected DigitalContentDetector $euDetector;
    protected WaiverConsentCheck $euConsentCheck;
    protected LoggerInterface $euLogger;
    protected WaiverEventWriter $euWriter;
    protected HttpRequest $euRequest;
    protected ModuleConfig $euModuleConfig;
    protected ScopeConfigInterface $euScopeConfig;
    protected ClientIp $euClientIp;
    protected RevokeOwed $euRevokeOwed;

    /**
     * Constructor.
     *
     * @param CheckoutSession $checkoutSession
     * @param DigitalContentDetector $detector
     * @param WaiverConsentCheck $consentCheck
     * @param LoggerInterface $logger
     * @param WaiverEventWriter $writer
     * @param HttpRequest $request
     * @param ModuleConfig $moduleConfig
     * @param ScopeConfigInterface $scopeConfig
     * @param ClientIp $clientIp
     * @param RevokeOwed $revokeOwed
     */
    public function __construct(
        CheckoutSession $checkoutSession,
        DigitalContentDetector $detector,
        WaiverConsentCheck $consentCheck,
        LoggerInterface $logger,
        WaiverEventWriter $writer,
        HttpRequest $request,
        ModuleConfig $moduleConfig,
        ScopeConfigInterface $scopeConfig,
        ClientIp $clientIp,
        RevokeOwed $revokeOwed
    ) {
        $this->euCheckoutSession = $checkoutSession;
        $this->euDetector = $detector;
        $this->euConsentCheck = $consentCheck;
        $this->euLogger = $logger;
        $this->euWriter = $writer;
        $this->euRequest = $request;
        $this->euModuleConfig = $moduleConfig;
        $this->euScopeConfig = $scopeConfig;
        $this->euClientIp = $clientIp;
        $this->euRevokeOwed = $revokeOwed;
    }

    /**
     * Mount: hydrate items + locale/jurisdiction context. Called by Magewire
     * once on initial render.
     *
     * @return void
     */
    public function mount(): void
    {
        try {
            $this->hydrateContext();
        } catch (\Throwable $e) {
            $this->loadError = true;
            $this->euLogger->warning(
                'Hyva Checkout WaiverStep mount failed: ' . $e->getMessage(),
                ['exception' => $e],
            );
        }
    }

    /**
     * Re-fetch context on every navigation hit so the per-jurisdiction hash
     * tracks the current billing country.
     *
     * @return void
     */
    public function refresh(): void
    {
        try {
            $this->hydrateContext();
        } catch (\Throwable $e) {
            $this->loadError = true;
            $this->euLogger->warning(
                'Hyva Checkout WaiverStep refresh failed: ' . $e->getMessage(),
                ['exception' => $e],
            );
        }
    }

    /**
     * Hyva navigator gate. Returns blocking error when consent is incomplete;
     * on success records the UI affirmation for each digital item.
     *
     * @param EvaluationResultFactory $resultFactory
     * @return EvaluationResultInterface
     */
    public function evaluateCompletion(EvaluationResultFactory $resultFactory): EvaluationResultInterface
    {
        if (!$this->isWaiverEnabled()) {
            return $resultFactory->createSuccess([], 'eu-withdrawal-waiver:consent:success');
        }
        $this->retryOwedRevoke();
        if ($this->loadError) {
            return $resultFactory->createErrorMessageEvent()
                ->withCustomEvent('eu-withdrawal-waiver:consent:error')
                ->withMessage((string) __('The digital-content consent step could not load. Please refresh and try again, or contact support.'))
                ->asBlocking();
        }
        if ($this->items === [] && !$this->hasDigitalItems()) {
            return $resultFactory->createSuccess([], 'eu-withdrawal-waiver:consent:success');
        }
        if (!$this->consentExpress || !$this->lossAck) {
            return $resultFactory->createErrorMessageEvent()
                ->withCustomEvent('eu-withdrawal-waiver:consent:error')
                ->withMessage((string) __('Please confirm both consent boxes to proceed with digital content delivery.'))
                ->asBlocking();
        }
        try {
            $items = $this->buildContext()['items'];
            if (!$this->hasConsentTexts($items)) {
                return $resultFactory->createErrorMessageEvent()
                    ->withCustomEvent('eu-withdrawal-waiver:consent:error')
                    ->withMessage((string) __('The digital-content consent step could not load. Please refresh and try again, or contact support.'))
                    ->asBlocking();
            }
            if (!$this->matchesDisplayedItems($items)) {
                // waiver.phtml answers this event with syncContext(), which shows the current text.
                return $resultFactory->createErrorMessageEvent()
                    ->withCustomEvent('eu-withdrawal-waiver:context-changed')
                    ->withMessage((string) __('The products or the consent text have changed. Please review the text and confirm both boxes again.'))
                    ->asBlocking();
            }
            $this->recordAffirmation($items);
        } catch (\Throwable $e) {
            $this->euLogger->warning(
                'Hyva Checkout WaiverStep affirmation write failed: ' . $e->getMessage(),
                ['exception' => $e],
            );
            return $resultFactory->createErrorMessageEvent()
                ->withCustomEvent('eu-withdrawal-waiver:consent:error')
                ->withMessage((string) __('We could not record your consent just now. Please try again.'))
                ->asBlocking();
        }
        return $resultFactory->createSuccess([], 'eu-withdrawal-waiver:consent:success');
    }

    /**
     * Magewire hook: the express consent box changed. Magewire 1 assigns the
     * returned value to the property. Unticking it revokes the waiver.
     *
     * @param mixed $value
     * @return bool
     */
    public function updatedConsentExpress($value): bool
    {
        if (!(bool) $value) {
            $this->recordRevoke();
        } else {
            $this->retryOwedRevoke();
        }
        return !$this->contextReplaced && $this->syncDisplayedContext() && (bool) $value;
    }

    /**
     * Magewire hook: the loss acknowledgment box changed. Magewire 1 assigns
     * the returned value to the property. Unticking it revokes the waiver.
     *
     * @param mixed $value
     * @return bool
     */
    public function updatedLossAck($value): bool
    {
        if (!(bool) $value) {
            $this->recordRevoke();
        } else {
            $this->retryOwedRevoke();
        }
        return !$this->contextReplaced && $this->syncDisplayedContext() && (bool) $value;
    }

    /**
     * Magewire listener for the checkout address events.
     *
     * @return void
     */
    public function syncContext(): void
    {
        $this->retryOwedRevoke();
        $this->syncDisplayedContext();
    }

    /**
     * When the cart or the legal text no longer matches what the customer is
     * looking at, show the current items and text with both boxes cleared;
     * the waiver given before no longer counts.
     *
     * @return bool False when the displayed context was replaced
     */
    protected function syncDisplayedContext(): bool
    {
        try {
            $context = $this->buildContext();
        } catch (\Throwable $e) {
            $this->loadError = true;
            $this->euLogger->warning(
                'Hyva Checkout WaiverStep update failed: ' . $e->getMessage(),
                ['exception' => $e],
            );
            return true;
        }
        $this->loadError = false;
        if ($this->matchesDisplayedItems($context['items'])) {
            $this->items = $context['items'];
            $this->locale = $context['locale'];
            $this->jurisdiction = $context['jurisdiction'];
            return true;
        }
        $this->consentExpress = false;
        $this->lossAck = false;
        $this->items = $context['items'];
        $this->locale = $context['locale'];
        $this->jurisdiction = $context['jurisdiction'];
        $this->contextReplaced = true;
        $this->recordRevoke($context['items']);
        return false;
    }

    /**
     * Whether the server-built items are the ones the customer is looking at.
     *
     * @param array<int, array<string, mixed>> $items
     * @return bool
     */
    protected function matchesDisplayedItems(array $items): bool
    {
        return $this->fingerprint($items) === $this->fingerprint($this->items);
    }

    /**
     * Item identity and the words of both texts in their locale: the same words under another country are the same.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<int, mixed>>
     */
    protected function fingerprint(array $items): array
    {
        return array_map(static fn ($item): array => [
            (int) ($item['quote_item_id'] ?? 0),
            (string) ($item['consent_text'] ?? ''),
            (string) ($item['acknowledgment_text'] ?? ''),
            (string) ($item['locale'] ?? ''),
        ], array_values($items));
    }

    /**
     * Whether the current quote holds digital items; a failed lookup counts as
     * yes, so the consent path below blocks and logs it.
     *
     * @return bool
     */
    protected function hasDigitalItems(): bool
    {
        try {
            return $this->buildContext()['items'] !== [];
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Whether every item carries both legal texts.
     *
     * @param array<int, array<string, mixed>> $items
     * @return bool
     */
    protected function hasConsentTexts(array $items): bool
    {
        foreach ($items as $item) {
            if ((string) ($item['consent_text'] ?? '') === '' || (string) ($item['acknowledgment_text'] ?? '') === '') {
                return false;
            }
        }
        return true;
    }

    /**
     * Same gate as the base OrderPlacementGuard, at the quote store scope:
     * both the module master switch and the checkout waiver switch must be on
     * before a consent affirmation is written.
     *
     * @return bool
     */
    protected function isWaiverEnabled(): bool
    {
        $storeId = (int) $this->euCheckoutSession->getQuote()->getStoreId();

        return $this->euModuleConfig->isEnabled($storeId)
            && $this->euScopeConfig->isSetFlag(WaiverStepBlock::XML_ENABLED, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Persist the genuine UI consent affirmation (EVT_AFFIRM) for each digital
     * item of the current quote, bound to the server-resolved text. An item
     * holding a waiver to other words is revoked first, so its earlier records
     * stay as they were.
     *
     * @param array<int, array<string, mixed>> $items
     * @return void
     */
    protected function recordAffirmation(array $items): void
    {
        $ip = $this->euClientIp->get();
        $ua = (string) $this->euRequest->getServerValue('HTTP_USER_AGENT', '');
        $this->euWriter->withCartLinesLock(array_column($items, 'quote_item_id'), function () use ($items, $ip, $ua) {
            foreach ($items as $item) {
                $event = $this->itemEvent($item, $ip, $ua);
                $this->euWriter->revokeOtherWording($event);
                $this->euWriter->upsert($event + [
                    'event_type' => WaiverEventReader::EVT_AFFIRM,
                    'consent_value' => 1,
                ]);
            }
        });
        $this->euRevokeOwed->clear();
    }

    /**
     * The step shows a waiver box unticked: revoke the waiver of each digital item of the current quote.
     *
     * The base writer records the revoke only for an item that holds a consent.
     *
     * @param array<int, array<string, mixed>>|null $items the items shown; null builds them from the quote
     * @return void
     */
    protected function recordRevoke(?array $items = null): void
    {
        try {
            $ip = $this->euClientIp->get();
            $ua = (string) $this->euRequest->getServerValue('HTTP_USER_AGENT', '');
            $items ??= $this->revokedItems();
            $revokeAll = function () use ($items, $ip, $ua): void {
                foreach ($items as $item) {
                    $this->euWriter->revoke($this->itemEvent($item, $ip, $ua));
                }
            };
            $this->euWriter->withCartLinesLock(array_column($items, 'quote_item_id'), $revokeAll);
            $this->euRevokeOwed->clear();
        } catch (\Throwable $e) {
            $this->euRevokeOwed->mark((int) $this->euCheckoutSession->getQuote()->getId());
            $this->euLogger->error(
                'Hyva Checkout WaiverStep could not record the revoked waiver: ' . $e->getMessage(),
                ['exception' => $e],
            );
        }
    }

    /**
     * Record again the revoke of this cart that could not be recorded before.
     *
     * @return void
     */
    protected function retryOwedRevoke(): void
    {
        if ($this->euRevokeOwed->isOwed((int) $this->euCheckoutSession->getQuote()->getId())) {
            $this->recordRevoke();
        }
    }

    /**
     * The digital items of the current quote with their texts; without the texts when those cannot be built, as a
     * revoke needs only the cart line.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function revokedItems(): array
    {
        try {
            return $this->buildContext()['items'];
        } catch (\Throwable $e) {
            $this->euLogger->warning(
                'Hyva Checkout WaiverStep revokes the waiver without its texts: ' . $e->getMessage(),
                ['exception' => $e],
            );
        }
        $items = [];
        $quote = $this->euCheckoutSession->getQuote();
        foreach ($this->euDetector->filterDigitalItems($quote->getAllVisibleItems()) as $qi) {
            $items[] = ['quote_item_id' => (int) $qi->getItemId(), 'sku' => (string) $qi->getSku()];
        }
        return $items;
    }

    /**
     * Waiver event of a cart item for the text the customer is shown.
     *
     * @param array<string, mixed> $item
     * @param string $ip
     * @param string $ua
     * @return array<string, mixed>
     */
    protected function itemEvent(array $item, string $ip, string $ua): array
    {
        return [
            'order_id' => 0,
            'quote_item_id' => (int) $item['quote_item_id'],
            'waiver_text_snapshot' => isset($item['consent_text'])
                ? (string) $item['consent_text'] . "\n\n---\n\n" . (string) ($item['acknowledgment_text'] ?? '')
                : null,
            'waiver_text_hash' => isset($item['waiver_text_hash']) ? (string) $item['waiver_text_hash'] : null,
            'locale' => isset($item['locale']) ? (string) $item['locale'] : null,
            'jurisdiction' => $item['jurisdiction'] ?? null,
            'product_sku' => (string) ($item['sku'] ?? ''),
            'ip' => $ip,
            'user_agent' => $ua,
        ];
    }

    /**
     * Show the current items and texts with both boxes unticked. What the
     * customer sees is what counts: a waiver given before is revoked, and the
     * customer ticks both boxes again to continue.
     *
     * @return void
     */
    protected function hydrateContext(): void
    {
        $this->loadError = false;
        $this->consentExpress = false;
        $this->lossAck = false;

        $revoked = !$this->isAlreadyOnPage();
        if ($revoked) {
            $this->recordRevoke();
        } else {
            $this->retryOwedRevoke();
        }
        try {
            $context = $this->buildContext();
        } catch (\Throwable $e) {
            if (!$revoked) {
                $this->recordRevoke();
            }
            throw $e;
        }
        $this->items = $context['items'];
        $this->locale = $context['locale'];
        $this->jurisdiction = $context['jurisdiction'];
    }

    /**
     * True when this render happens inside a parent component that already shows the step.
     *
     * A failed Place Order renders the one-page checkout again, and the page keeps the step and its boxes as they are.
     * Without the means to tell, the answer is false: the waiver is revoked and the customer ticks the boxes again.
     *
     * @return bool
     */
    protected function isAlreadyOnPage(): bool
    {
        try {
            $block = method_exists($this, 'getParent') ? $this->getParent() : null;
            if (!$block instanceof AbstractBlock) {
                return false;
            }
            $name = (string) $block->getNameInLayout();
            $layout = $block->getLayout();
            $parentName = $layout->getParentName($name);
            while ($parentName) {
                $parent = $layout->getBlock($parentName);
                $component = $parent instanceof AbstractBlock ? $parent->getData('magewire') : null;
                if (is_object($component) && method_exists($component, 'childHasBeenRendered')
                    && $component->childHasBeenRendered($name)) {
                    return true;
                }
                $parentName = $layout->getParentName($parentName);
            }
        } catch (\Throwable $e) {
            $this->euLogger->warning(
                'Hyva Checkout WaiverStep cannot tell whether the page already shows the step: ' . $e->getMessage(),
                ['exception' => $e],
            );
        }
        return false;
    }

    /**
     * Digital items of the current quote with the consent texts and hash the
     * cart is shown: while every item holds an affirmation of one wording, that
     * wording; otherwise those for the store locale and the billing country, or
     * the store's default country while the billing country is not known.
     *
     * @return array{items: array<int, array<string, mixed>>, locale: string, jurisdiction: ?string}
     */
    protected function buildContext(): array
    {
        $quote = $this->euCheckoutSession->getQuote();
        $digital = $this->euDetector->filterDigitalItems($quote->getAllVisibleItems());
        $texts = $this->euConsentCheck->textsForCart($quote);

        $items = [];
        foreach ($digital as $qi) {
            $items[] = [
                'quote_item_id' => (int) $qi->getItemId(),
                'sku' => (string) $qi->getSku(),
                'name' => (string) $qi->getName(),
                'qty' => (float) $qi->getQty(),
                'consent_text' => $texts['consent'],
                'acknowledgment_text' => $texts['acknowledgment'],
                'waiver_text_hash' => $texts['hash'],
                'locale' => $texts['locale'],
                'jurisdiction' => $texts['jurisdiction'],
            ];
        }

        return ['items' => $items, 'locale' => $texts['locale'], 'jurisdiction' => $texts['jurisdiction']];
    }
}
