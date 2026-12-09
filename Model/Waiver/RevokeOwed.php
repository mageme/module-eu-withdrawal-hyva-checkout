<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace Hyva\MageMeEUWithdrawalCheckout\Model\Waiver;

use Magento\Checkout\Model\Session as CheckoutSession;

/**
 * The cart of this checkout session whose waiver the customer withdrew while the revoke could not be recorded.
 *
 * The step records the revoke again on its next render or interaction, and the consent records are not written at
 * Place Order while it is owed.
 */
class RevokeOwed
{
    private const KEY = 'mageme_eu_withdrawal_revoke_owed';

    /**
     * Constructor.
     *
     * @param CheckoutSession $session
     */
    public function __construct(private readonly CheckoutSession $session)
    {
    }

    /**
     * Remember that the revoke of the cart's waiver could not be recorded.
     *
     * @param int $quoteId
     * @return void
     */
    public function mark(int $quoteId): void
    {
        $this->session->setData(self::KEY, $quoteId);
    }

    /**
     * Forget the owed revoke: it was recorded, or the customer gave the waiver again.
     *
     * @return void
     */
    public function clear(): void
    {
        $this->session->getData(self::KEY, true);
    }

    /**
     * Whether a revoke of the cart's waiver is owed.
     *
     * @param int $quoteId
     * @return bool
     */
    public function isOwed(int $quoteId): bool
    {
        return $quoteId > 0 && (int) $this->session->getData(self::KEY) === $quoteId;
    }
}
