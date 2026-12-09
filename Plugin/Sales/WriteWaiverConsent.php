<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace Hyva\MageMeEUWithdrawalCheckout\Plugin\Sales;

use Hyva\MageMeEUWithdrawalCheckout\Model\Waiver\RevokeOwed;
use MageMe\EUWithdrawal\Model\ModuleConfig;
use MageMe\EUWithdrawal\Model\Scope\WithdrawalScope;
use MageMe\EUWithdrawal\Model\Security\ClientIp;
use MageMe\EUWithdrawal\Model\Waiver\WaiverConsentCheck;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventReader;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventWriter;
use MageMe\EUWithdrawal\Service\DigitalContentDetector;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\State;
use Magento\Quote\Api\CartManagementInterface as Subject;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Promotes the customer's genuine digital-content waiver affirmation into the
 * permanent consent record at place-order. It does NOT originate consent: the
 * storefront waiver step (`Magewire\Checkout\WaiverStep`) records the UI
 * affirmation (EVT_AFFIRM) when the customer actually ticks both boxes; this
 * plugin only writes EVT_CONSENT + EVT_LOSS for items that hold an affirmation,
 * with the wording, locale and country of that affirmation: the words the
 * customer ticked the boxes beside. Items without an affirmation are left
 * untouched, so the base `OrderPlacementGuard` blocks them; items that already
 * hold all three records are not written again.
 */
class WriteWaiverConsent
{
    private const XML_DIGITAL_ENABLED = 'mageme_eu_withdrawal/digital_waiver/enabled';

    /**
     * Areas where a quote is submitted directly by the storefront or a web API client (a payment method such as
     * PayPal Express); an order created in the admin is left alone.
     */
    private const SUBMIT_AREAS = ['frontend', 'webapi_rest', 'webapi_soap', 'graphql'];

    /**
     * Quotes placeOrder() has already promoted, so the submit() it runs on them does not write again.
     *
     * @var \WeakMap<CartInterface, true>
     */
    private \WeakMap $promotedQuotes;

    /**
     * Constructor.
     *
     * @param DigitalContentDetector $detector
     * @param WaiverConsentCheck $consentCheck
     * @param WaiverEventWriter $writer
     * @param CartRepositoryInterface $cartRepo
     * @param HttpRequest $request
     * @param LoggerInterface $logger
     * @param WaiverEventReader $reader
     * @param ScopeConfigInterface $scopeConfig
     * @param WithdrawalScope $withdrawalScope
     * @param ModuleConfig $moduleConfig
     * @param ClientIp $clientIp
     * @param State $appState
     * @param RevokeOwed $revokeOwed
     */
    public function __construct(
        private readonly DigitalContentDetector $detector,
        private readonly WaiverConsentCheck $consentCheck,
        private readonly WaiverEventWriter $writer,
        private readonly CartRepositoryInterface $cartRepo,
        private readonly HttpRequest $request,
        private readonly LoggerInterface $logger,
        private readonly WaiverEventReader $reader,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly WithdrawalScope $withdrawalScope,
        private readonly ModuleConfig $moduleConfig,
        private readonly ClientIp $clientIp,
        private readonly State $appState,
        private readonly RevokeOwed $revokeOwed,
    ) {
        $this->promotedQuotes = new \WeakMap();
    }

    /**
     * Before place order.
     *
     * @param Subject $subject
     * @param int $cartId
     * @param mixed $paymentMethod
     * @return array
     */
    public function beforePlaceOrder(Subject $subject, int $cartId, $paymentMethod = null): array
    {
        try {
            $quote = $this->cartRepo->get($cartId);
            $this->promoteConsentForDigital($quote);
            $this->promotedQuotes[$quote] = true;
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Hyva Checkout WriteWaiverConsent: ' . $e->getMessage(),
                ['exception' => $e],
            );
        }
        return [$cartId, $paymentMethod];
    }

    /**
     * Before submit: a payment method that submits the quote directly (PayPal Express) skips placeOrder().
     *
     * @param Subject $subject
     * @param CartInterface $quote
     * @param mixed $orderData
     * @return null
     */
    public function beforeSubmit(Subject $subject, CartInterface $quote, $orderData = [])
    {
        if (isset($this->promotedQuotes[$quote]) || !in_array($this->areaCode(), self::SUBMIT_AREAS, true)) {
            return null;
        }
        try {
            $this->promoteConsentForDigital($quote);
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Hyva Checkout WriteWaiverConsent: ' . $e->getMessage(),
                ['exception' => $e],
            );
        }
        return null;
    }

    /**
     * The area of the current request, or null when none is set.
     *
     * @return string|null
     */
    private function areaCode(): ?string
    {
        try {
            return $this->appState->getAreaCode();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Promote consent for digital.
     *
     * @param CartInterface $quote
     * @return void
     */
    private function promoteConsentForDigital(CartInterface $quote): void
    {
        $storeId = (int) $quote->getStoreId();
        if (!$this->moduleConfig->isEnabled($storeId)) {
            return;
        }
        if (!$this->scopeConfig->isSetFlag(self::XML_DIGITAL_ENABLED, ScopeInterface::SCOPE_STORE, $storeId)) {
            return;
        }
        if (!$this->withdrawalScope->quoteInScope($quote)) {
            return;
        }
        $digital = $this->detector->filterDigitalItems($quote->getAllVisibleItems());
        if ($digital === []) {
            return;
        }
        // The customer withdrew the waiver in this checkout and the revoke is not recorded yet.
        if ($this->areaCode() === 'frontend' && $this->revokeOwed->isOwed((int) $quote->getId())) {
            return;
        }

        $bases = [];
        foreach ($digital as $qi) {
            $quoteItemId = (int) $qi->getItemId();
            $bases[$quoteItemId] = [
                'order_id' => 0,
                'quote_item_id' => $quoteItemId,
                'consent_value' => 1,
                'ip' => $this->clientIp->get(),
                'user_agent' => (string) $this->request->getServerValue('HTTP_USER_AGENT', ''),
                'product_sku' => (string) $qi->getSku(),
            ];
        }
        $this->writer->withCartLinesLock(array_keys($bases), function () use ($bases): void {
            foreach ($bases as $quoteItemId => $base) {
                $events = $this->reader->findQuoteEvents($quoteItemId);
                $affirmation = $this->affirmation($events);
                if ($affirmation === null || $this->consentCheck->countingSet($events) !== []) {
                    continue;
                }
                $shown = [
                    'waiver_text_snapshot' => $affirmation['waiver_text_snapshot'] ?? null,
                    'waiver_text_hash' => $affirmation['waiver_text_hash'] ?? null,
                    'locale' => $affirmation['locale'] ?? null,
                    'jurisdiction' => $affirmation['jurisdiction'] ?? null,
                ];
                $this->writer->write($shown + $base + ['event_type' => WaiverEventReader::EVT_CONSENT]);
                $this->writer->write($shown + $base + ['event_type' => WaiverEventReader::EVT_LOSS]);
            }
        });
    }

    /**
     * The customer's latest UI affirmation of the line.
     *
     * @param list<array<string, mixed>> $events the line's records since its last revoke
     * @return array<string, mixed>|null
     */
    private function affirmation(array $events): ?array
    {
        $affirmation = null;
        foreach ($events as $event) {
            if (($event['event_type'] ?? '') === WaiverEventReader::EVT_AFFIRM && $this->consentCheck->counts($event)) {
                $affirmation = $event;
            }
        }
        return $affirmation;
    }
}
