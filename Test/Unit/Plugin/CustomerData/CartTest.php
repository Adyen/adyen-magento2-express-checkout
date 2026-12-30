<?php

declare(strict_types=1);

namespace Adyen\ExpressCheckout\Test\Unit\Plugin\CustomerData;

use Adyen\ExpressCheckout\Plugin\CustomerData\Cart;
use Adyen\Payment\Api\AdyenPaymentMethodManagementInterface;
use Adyen\Payment\Helper\ChargedCurrency;
use Adyen\Payment\Model\AdyenAmountCurrency;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Magento\Checkout\CustomerData\Cart as Subject;
use Magento\Checkout\Model\Session;
use Magento\Framework\View\LayoutInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteIdToMaskedQuoteIdInterface;
use PHPUnit\Framework\MockObject\MockObject;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class CartTest extends AbstractAdyenTestCase
{
    protected Cart $cartPlugin;
    protected AdyenPaymentMethodManagementInterface|MockObject $adyenPaymentMethodManagementMock;
    protected Session|MockObject $checkoutSessionMock;
    protected QuoteIdToMaskedQuoteIdInterface|MockObject $maskedQuoteMock;
    protected LayoutInterface|MockObject $layoutMock;
    protected ChargedCurrency|MockObject $chargedCurrencyMock;
    protected Quote|MockObject $quoteMock;
    protected Subject|MockObject $subjectMock;

    public function setUp(): void
    {
        parent::setUp();
        $this->adyenPaymentMethodManagementMock = $this->createMock(AdyenPaymentMethodManagementInterface::class);
        $this->checkoutSessionMock = $this->createMock(Session::class);
        $this->maskedQuoteMock = $this->createMock(QuoteIdToMaskedQuoteIdInterface::class);
        $this->layoutMock = $this->createMock(LayoutInterface::class);
        $this->chargedCurrencyMock = $this->createMock(ChargedCurrency::class);
        $this->quoteMock = $this->createMock(Quote::class);
        $this->subjectMock = $this->createMock(Subject::class);

        $this->checkoutSessionMock->method('getQuote')->willReturn($this->quoteMock);

        $this->cartPlugin = new Cart(
            $this->adyenPaymentMethodManagementMock,
            $this->checkoutSessionMock,
            $this->maskedQuoteMock,
            $this->layoutMock,
            $this->chargedCurrencyMock
        );
    }

    public function testCartSectionContainsGrandTotal(): void
    {
        $this->checkoutSessionMock->method('getQuoteId')->willReturn('1');
        $this->adyenPaymentMethodManagementMock->method('getPaymentMethods')->willReturn('[]');
        $this->maskedQuoteMock->method('execute')->willReturn('masked_id');
        $this->chargedCurrencyMock->expects($this->once())
            ->method('getQuoteAmountCurrency')
            ->with($this->quoteMock)
            ->willReturn(new AdyenAmountCurrency(121.00, 'EUR'));

        $result = $this->cartPlugin->afterGetSectionData($this->subjectMock, ['subtotalAmount' => 100.00]);

        $this->assertSame(100.00, $result['subtotalAmount']);
        $this->assertEquals(121.00, $result['adyen_grand_total']);
    }

    public function testCartSectionWithoutQuoteHasNoGrandTotal(): void
    {
        $this->checkoutSessionMock->method('getQuoteId')->willReturn(null);
        $this->chargedCurrencyMock->expects($this->never())->method('getQuoteAmountCurrency');

        $result = $this->cartPlugin->afterGetSectionData($this->subjectMock, []);

        $this->assertNull($result['adyen_grand_total']);
    }
}
