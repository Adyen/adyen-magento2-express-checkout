<?php
declare(strict_types=1);

namespace Adyen\ExpressCheckout\Test\Unit\Model;

use Adyen\ExpressCheckout\Helper\LineItemsDataBuilder;
use Adyen\ExpressCheckout\Model\AdyenInitPayments;
use Adyen\Payment\Gateway\Http\Client\TransactionPayment;
use Adyen\Payment\Gateway\Http\TransferFactory;
use Adyen\Payment\Helper\Config;
use Adyen\Payment\Helper\Data;
use Adyen\Payment\Helper\PaymentMethods;
use Adyen\Payment\Helper\PaymentResponseHandler;
use Adyen\Payment\Helper\PlatformInfo;
use Adyen\Payment\Helper\ReturnUrlHelper;
use Adyen\Payment\Helper\ShopperConversionId;
use Adyen\Payment\Helper\Util\CheckoutStateDataValidator;
use Adyen\Payment\Helper\Vault;
use Adyen\Payment\Helper\Requests;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\ValidatorException;
use Magento\Payment\Gateway\Http\ClientException;
use Magento\Payment\Helper\Data as DataHelper;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class AdyenInitPaymentsTest extends AbstractAdyenTestCase
{
    private AdyenInitPayments $adyenInitPayments;
    private CartRepositoryInterface|MockObject $cartRepository;
    private Config|MockObject $configHelper;
    private CheckoutStateDataValidator|MockObject $checkoutStateDataValidator;
    private TransferFactory|MockObject $transferFactory;
    private TransactionPayment|MockObject $transactionPaymentClient;
    private Data|MockObject $adyenHelper;
    private PaymentResponseHandler|MockObject $paymentResponseHandler;
    private MaskedQuoteIdToQuoteIdInterface|MockObject $maskedQuoteIdToQuoteId;
    private Vault|MockObject $vaultHelper;
    private UserContextInterface|MockObject $userContext;
    private Requests|MockObject $requestHelper;
    private PlatformInfo|MockObject $platformInfo;
    private MockObject $quote;
    private MockObject $transferMock;
    private MockObject $returnUrlHelper;
    private MockObject $shopperConversionId;
    private MockObject $paymentMethodsHelper;
    private MockObject $dataHelper;
    private MockObject $lineItemsDataBuilder;
    private array $headers;
    private string $stateData;

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        $this->cartRepository = $this->createMock(CartRepositoryInterface::class);
        $this->configHelper = $this->createMock(Config::class);
        $this->returnUrlHelper = $this->createMock(ReturnUrlHelper::class);
        $this->checkoutStateDataValidator = $this->createMock(CheckoutStateDataValidator::class);
        $this->transferFactory = $this->createMock(TransferFactory::class);
        $this->transactionPaymentClient = $this->createMock(TransactionPayment::class);
        $this->adyenHelper = $this->createMock(Data::class);
        $this->platformInfo = $this->createMock(PlatformInfo::class);
        $this->paymentResponseHandler = $this->createMock(PaymentResponseHandler::class);
        $this->maskedQuoteIdToQuoteId = $this->createMock(MaskedQuoteIdToQuoteIdInterface::class);
        $this->vaultHelper = $this->createMock(Vault::class);
        $this->userContext = $this->createMock(UserContextInterface::class);
        $this->requestHelper = $this->createMock(Requests::class);

        $this->quote = $this->createMock(Quote::class);
        $this->transferMock = $this->createMock(\Magento\Payment\Gateway\Http\TransferInterface::class);
        $this->shopperConversionId = $this->createMock(ShopperConversionId::class);
        $this->paymentMethodsHelper = $this->createMock(PaymentMethods::class);
        $this->dataHelper = $this->createMock(DataHelper::class);
        $this->lineItemsDataBuilder = $this->createMock(LineItemsDataBuilder::class);

        $this->headers = [
            'external-platform-name' => 'magento',
            'external-platform-version' => '2.x.x',
            'external-platform-edition' => 'Community',
            'merchant-application-name' => 'adyen-magento2',
            'merchant-application-version' => '1.2.3',
            'external-platform-frontendtype' => 'default'
        ];

        $this->stateData = json_encode([
            'paymentMethod' => ['type' => 'paypal'],
            'clientStateDataIndicator' => true
        ]);

        $this->adyenInitPayments = new AdyenInitPayments(
            $this->cartRepository,
            $this->configHelper,
            $this->returnUrlHelper,
            $this->checkoutStateDataValidator,
            $this->transferFactory,
            $this->transactionPaymentClient,
            $this->adyenHelper,
            $this->paymentResponseHandler,
            $this->maskedQuoteIdToQuoteId,
            $this->vaultHelper,
            $this->userContext,
            $this->requestHelper,
            $this->platformInfo,
            $this->paymentMethodsHelper,
            $this->dataHelper,
            $this->lineItemsDataBuilder,
            $this->shopperConversionId
        );
    }

    public function testExecuteThrowsExceptionForInvalidJson(): void
    {
        $this->cartRepository->method('get')->willReturn($this->quote);
        $this->quote->method('reserveOrderId')->willReturnSelf();
        $this->expectException(ValidatorException::class);
        $this->adyenInitPayments->execute('{invalid_json}', 1);
    }

    public function testExecuteThrowsExceptionForInvalidPaymentMethod(): void
    {
        $this->cartRepository->method('get')->willReturn($this->quote);
        $stateData = json_encode(['paymentMethod' => ['type' => 'ideal']]);
        $this->expectException(ValidatorException::class);
        $this->adyenInitPayments->execute($stateData, 1);
    }

    public function testExecuteUsesMaskedQuoteId(): void
    {
        $maskedId = 'abc123';
        $quoteId  = 42;

        $this->quote->method('reserveOrderId')->willReturnSelf();
        $this->cartRepository->method('save')->with($this->quote);

        $this->maskedQuoteIdToQuoteId->method('execute')
            ->with($maskedId)
            ->willReturn($quoteId);

        $this->cartRepository->method('get')->with($quoteId)->willReturn($this->quote);
        $this->quote->method('getStoreId')->willReturn(1);
        $this->quote->method('getReservedOrderId')->willReturn('order123');
        $this->quote->method('__call')->willReturnMap([
            ['getQuoteCurrencyCode', [], 'EUR'],
            ['getSubtotalWithDiscount', [], 100.0],
        ]);

        $this->returnUrlHelper->method('getStoreReturnUrl')
            ->willReturn('https://example.test/adyen/return');
        $this->shopperConversionId->method('getShopperConversionId')
            ->willReturn(null);

        $pmInstance = $this->createMock(\Magento\Payment\Model\MethodInterface::class);
        $this->dataHelper->method('getMethodInstance')
            ->with('adyen_paypal')
            ->willReturn($pmInstance);

        $this->paymentMethodsHelper->method('getRequiresLineItems')
            ->with($pmInstance)
            ->willReturn(false);
        $this->lineItemsDataBuilder->method('getOpenInvoiceDataForQuote')
            ->willReturn([]);

        $this->platformInfo->method('buildRequestHeaders')->willReturn($this->headers);
        $this->adyenHelper->method('formatAmount')->with(100.0, 'EUR')->willReturn(10000);
        $this->checkoutStateDataValidator->method('getValidatedAdditionalData')
            ->willReturn(json_decode($this->stateData, true));
        $this->configHelper->method('getMerchantAccount')->with(1)->willReturn('TestMerchant');

        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_GUEST);

        $this->transferFactory->method('create')->willReturn($this->transferMock);
        $this->transactionPaymentClient->method('placeRequest')->willReturn([
            ['resultCode' => 'Pending', 'action' => null],
        ]);
        $this->paymentResponseHandler->method('formatPaymentResponse')
            ->with('Pending', null)
            ->willReturn(['status' => 'success']);

        $result = $this->adyenInitPayments->execute($this->stateData, null, $maskedId);

        $this->assertJson($result);
        $this->assertStringContainsString('success', $result);
    }

    /**
     * @param int|null $cartId
     * @param string|null $maskedId
     * @param int|null $quoteCustomerId
     * @param int $userType
     * @param int|null $userId
     * @param int $expectedQuoteId
     */
    #[DataProvider('quoteSelectionProvider')]
    public function testExecuteUsesTheQuoteTheShopperPaysFor(
        ?int $cartId,
        ?string $maskedId,
        ?int $quoteCustomerId,
        int $userType,
        ?int $userId,
        int $expectedQuoteId
    ): void {
        $this->maskedQuoteIdToQuoteId->method('execute')->with('express-quote')->willReturn(42);
        $this->userContext->method('getUserType')->willReturn($userType);
        $this->userContext->method('getUserId')->willReturn($userId);

        $this->cartRepository->expects($this->once())
            ->method('get')
            ->with($expectedQuoteId)
            ->willReturn($this->quote);
        $this->quote->method('getStoreId')->willReturn(1);
        $this->quote->method('getReservedOrderId')->willReturn('order123');
        $this->quote->method('__call')->willReturnMap([
            ['getCustomerId', [], $quoteCustomerId],
            ['getQuoteCurrencyCode', [], 'EUR'],
            ['getSubtotalWithDiscount', [], 30.0],
        ]);

        $this->returnUrlHelper->method('getStoreReturnUrl')->willReturn('https://example.test/adyen/return');
        $this->dataHelper->method('getMethodInstance')
            ->willReturn($this->createMock(MethodInterface::class));
        $this->paymentMethodsHelper->method('getRequiresLineItems')->willReturn(false);
        $this->platformInfo->method('buildRequestHeaders')->willReturn($this->headers);
        $this->checkoutStateDataValidator->method('getValidatedAdditionalData')
            ->willReturn(json_decode($this->stateData, true));
        $this->configHelper->method('getMerchantAccount')->willReturn('TestMerchant');
        $this->transferFactory->method('create')->willReturn($this->transferMock);
        $this->transactionPaymentClient->expects($this->once())->method('placeRequest')->willReturn([
            ['resultCode' => 'Pending', 'action' => null],
        ]);
        $this->paymentResponseHandler->method('formatPaymentResponse')->willReturn(['status' => 'success']);

        $result = $this->adyenInitPayments->execute($this->stateData, $cartId, $maskedId);

        $this->assertStringContainsString('success', $result);
    }

    public static function quoteSelectionProvider(): array
    {
        $guest = UserContextInterface::USER_TYPE_GUEST;
        $customer = UserContextInterface::USER_TYPE_CUSTOMER;

        return [
            'customer, both ids' => [7, 'express-quote', 5, $customer, 5, 42],
            'customer, both ids of the same quote' => [42, 'express-quote', 5, $customer, 5, 42],
            'customer, cart id only' => [7, null, 5, $customer, 5, 7],
            'customer, empty masked id' => [7, '', 5, $customer, 5, 7],
            'customer, masked id only' => [null, 'express-quote', 5, $customer, 5, 42],
            'guest, both ids' => [7, 'express-quote', null, $guest, null, 42],
            'guest, masked id only' => [null, 'express-quote', null, $guest, null, 42],
        ];
    }

    /**
     * @param int|null $quoteCustomerId
     * @param int $userType
     * @param int|null $userId
     */
    #[DataProvider('foreignQuoteProvider')]
    public function testExecuteRejectsQuoteOfAnotherShopper(
        ?int $quoteCustomerId,
        int $userType,
        ?int $userId
    ): void {
        $this->maskedQuoteIdToQuoteId->method('execute')->with('foreign-quote')->willReturn(42);
        $this->userContext->method('getUserType')->willReturn($userType);
        $this->userContext->method('getUserId')->willReturn($userId);
        $this->cartRepository->method('get')->with(42)->willReturn($this->quote);
        $this->quote->method('__call')->willReturnMap([['getCustomerId', [], $quoteCustomerId]]);

        $this->quote->expects($this->never())->method('reserveOrderId');
        $this->cartRepository->expects($this->never())->method('save');
        $this->transactionPaymentClient->expects($this->never())->method('placeRequest');
        $this->expectException(NoSuchEntityException::class);

        $this->adyenInitPayments->execute($this->stateData, 7, 'foreign-quote');
    }

    public static function foreignQuoteProvider(): array
    {
        return [
            'customer, quote of another customer' => [6, UserContextInterface::USER_TYPE_CUSTOMER, 5],
            'customer, quote of a guest' => [null, UserContextInterface::USER_TYPE_CUSTOMER, 5],
            'guest, quote of a customer' => [6, UserContextInterface::USER_TYPE_GUEST, null],
        ];
    }

    #[DataProvider('missingQuoteIdProvider')]
    public function testExecuteRejectsMissingQuoteIds(?string $maskedQuoteId): void
    {
        $this->maskedQuoteIdToQuoteId->expects($this->never())->method('execute');
        $this->cartRepository->expects($this->never())->method('get');

        $this->expectException(NoSuchEntityException::class);

        $this->adyenInitPayments->execute($this->stateData, null, $maskedQuoteId);
    }

    public static function missingQuoteIdProvider(): array
    {
        return [
            'both ids are null' => [null],
            'masked id is empty' => ['']
        ];
    }

    public function testExecuteThrowsClientException(): void
    {
        $this->quote->method('reserveOrderId')->willReturnSelf();
        $this->cartRepository->method('save')->with($this->quote);

        $this->cartRepository->method('get')->willReturn($this->quote);
        $this->quote->method('getStoreId')->willReturn(1);
        $this->quote->method('getReservedOrderId')->willReturn('order123');
        $this->quote->method('__call')->willReturnMap([
            ['getQuoteCurrencyCode', [], 'USD'],
            ['getSubtotalWithDiscount', [], 99],
        ]);

        $this->returnUrlHelper->method('getStoreReturnUrl')
            ->willReturn('https://example.test/adyen/return');
        $this->shopperConversionId->method('getShopperConversionId')
            ->willReturn(null);

        $pmInstance = $this->createMock(MethodInterface::class);
        $this->dataHelper->method('getMethodInstance')
            ->with('adyen_paypal')
            ->willReturn($pmInstance);

        $this->paymentMethodsHelper->method('getRequiresLineItems')
            ->with($pmInstance)
            ->willReturn(false);
        $this->lineItemsDataBuilder->method('getOpenInvoiceDataForQuote')
            ->willReturn([]);

        $this->platformInfo->method('buildRequestHeaders')->willReturn($this->headers);
        $this->checkoutStateDataValidator->method('getValidatedAdditionalData')
            ->willReturn(json_decode($this->stateData, true));
        $this->adyenHelper->method('formatAmount')->with(99, 'USD')->willReturn(9900);
        $this->configHelper->method('getMerchantAccount')->with(1)->willReturn('TestMerchant');
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_GUEST);
        $this->transferFactory->method('create')->willReturn($this->transferMock);

        $this->transactionPaymentClient->method('placeRequest')
            ->willThrowException(new \Exception('Simulated error'));

        $this->expectException(ClientException::class);

        $this->adyenInitPayments->execute($this->stateData, 1);
    }

    public function testExecuteWithLoggedInUserRecurringDisabled(): void
    {
        $this->quote->method('reserveOrderId')->willReturnSelf();
        $this->cartRepository->method('save')->with($this->quote);

        $this->quote->method('getReservedOrderId')->willReturn('order321');
        $this->quote->method('getStoreId')->willReturn(1);
        $this->quote->method('__call')->willReturnMap([
            ['getQuoteCurrencyCode', [], 'USD'],
            ['getSubtotalWithDiscount', [], 25.5],
        ]);

        $this->returnUrlHelper->method('getStoreReturnUrl')
            ->willReturn('https://example.test/adyen/return');

        $this->shopperConversionId->method('getShopperConversionId')
            ->willReturn(null);

        $pmInstance = $this->createMock(MethodInterface::class);
        $this->dataHelper->method('getMethodInstance')
            ->with('adyen_paypal')
            ->willReturn($pmInstance);

        $this->paymentMethodsHelper->method('getRequiresLineItems')
            ->with($pmInstance)
            ->willReturn(false);
        $this->lineItemsDataBuilder->method('getOpenInvoiceDataForQuote')
            ->willReturn([]);

        $stateData = json_encode([
            'paymentMethod' => ['type' => 'paypal'],
            'someOtherKey' => 'value',
        ]);

        $this->cartRepository->method('get')->willReturn($this->quote);
        $this->platformInfo->method('buildRequestHeaders')->willReturn($this->headers);
        $this->adyenHelper->method('formatAmount')->with(25.5, 'USD')->willReturn(2550);
        $this->checkoutStateDataValidator->method('getValidatedAdditionalData')
            ->willReturn(json_decode($stateData, true));
        $this->configHelper->method('getMerchantAccount')->with(1)->willReturn('TestMerchant');

        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->userContext->method('getUserId')->willReturn(10);
        $this->vaultHelper->method('getPaymentMethodRecurringActive')
            ->with('adyen_paypal', 1)
            ->willReturn(false);
        $this->requestHelper->method('getShopperReference')
            ->with(10, null)
            ->willReturn('ref-10');

        $this->transferFactory->method('create')->willReturn($this->transferMock);
        $this->transactionPaymentClient->method('placeRequest')->willReturn([
            ['resultCode' => 'Pending', 'action' => null],
        ]);
        $this->paymentResponseHandler->method('formatPaymentResponse')
            ->with('Pending', null)
            ->willReturn(['status' => 'success']);

        $response = $this->adyenInitPayments->execute($stateData, 1);

        $this->assertJson($response);
        $this->assertStringContainsString('success', $response);
    }

    public function testExecuteWithHasOnlyGiftCardsCleansUpResponse(): void
    {
        $this->quote->method('reserveOrderId')->willReturnSelf();
        $this->cartRepository->method('save')->with($this->quote);

        $this->cartRepository->method('get')->willReturn($this->quote);
        $this->quote->method('getReservedOrderId')->willReturn('order789');
        $this->quote->method('getStoreId')->willReturn(1);
        $this->quote->method('__call')->willReturnMap([
            ['getQuoteCurrencyCode', [], 'USD'],
            ['getSubtotalWithDiscount', [], 70],
        ]);

        $this->returnUrlHelper->method('getStoreReturnUrl')
            ->willReturn('https://example.test/adyen/return');
        $this->shopperConversionId->method('getShopperConversionId')
            ->willReturn(null);

        $pmInstance = $this->createMock(MethodInterface::class);
        $this->dataHelper->method('getMethodInstance')
            ->with('adyen_paypal')
            ->willReturn($pmInstance);
        $this->paymentMethodsHelper->method('getRequiresLineItems')
            ->with($pmInstance)
            ->willReturn(false);
        $this->lineItemsDataBuilder->method('getOpenInvoiceDataForQuote')
            ->willReturn([]);

        $this->platformInfo->method('buildRequestHeaders')->willReturn($this->headers);
        $this->adyenHelper->method('formatAmount')->with(70, 'USD')->willReturn(7000);
        $this->checkoutStateDataValidator->method('getValidatedAdditionalData')
            ->willReturn(json_decode($this->stateData, true));
        $this->configHelper->method('getMerchantAccount')->with(1)->willReturn('Merchant');
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_GUEST);
        $this->transferFactory->method('create')->willReturn($this->transferMock);

        $this->transactionPaymentClient->method('placeRequest')->willReturn([
            'hasOnlyGiftCards' => true,
            ['resultCode' => 'Pending', 'action' => null],
        ]);

        $this->paymentResponseHandler->method('formatPaymentResponse')
            ->with('Pending', null)
            ->willReturn(['status' => 'cleaned']);

        $response = $this->adyenInitPayments->execute($this->stateData, 1);

        $this->assertJson($response);
        $this->assertStringContainsString('cleaned', $response);
    }

    public function testExecuteWithMalformedStateDataArray(): void
    {
        $malformedStateData = json_encode([
            'paymentMethod' => []
        ]);

        $this->quote->method('getStoreId')->willReturn(1);
        $this->cartRepository->method('get')->willReturn($this->quote);
        $this->checkoutStateDataValidator->method('getValidatedAdditionalData')->willReturn(json_decode($malformedStateData, true));

        $this->expectException(ValidatorException::class);
        $this->expectExceptionMessage('Error with payment method please select different payment method.');

        $this->adyenInitPayments->execute($malformedStateData, 1);
    }

    public function testExecuteAddsLineItemsWhenRequired(): void
    {
        $this->quote->method('reserveOrderId')->willReturnSelf();
        $this->cartRepository->method('save')->with($this->quote);

        $this->cartRepository->method('get')->willReturn($this->quote);
        $this->quote->method('getStoreId')->willReturn(1);
        $this->quote->method('getReservedOrderId')->willReturn('orderLI');
        $this->quote->method('__call')->willReturnMap([
            ['getQuoteCurrencyCode', [], 'EUR'],
            ['getSubtotalWithDiscount', [], 12.34],
        ]);

        $this->platformInfo->method('buildRequestHeaders')->willReturn($this->headers);
        $this->adyenHelper->method('formatAmount')->with(12.34, 'EUR')->willReturn(1234);
        $this->checkoutStateDataValidator->method('getValidatedAdditionalData')
            ->willReturn(json_decode($this->stateData, true));
        $this->configHelper->method('getMerchantAccount')->with(1)->willReturn('MA');
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_GUEST);
        $this->transferFactory->method('create')->willReturn($this->transferMock);

        $pmInstance = $this->createMock(MethodInterface::class);
        $this->dataHelper->method('getMethodInstance')->with('adyen_paypal')->willReturn($pmInstance);
        $this->paymentMethodsHelper->method('getRequiresLineItems')->with($pmInstance)->willReturn(true);
        $this->lineItemsDataBuilder->method('getOpenInvoiceDataForQuote')->willReturn([
            'lineItems' => [['id' => 'sku-1', 'amountIncludingTax' => 1234, 'description' => 'Test']]
        ]);

        $this->transactionPaymentClient->method('placeRequest')->willReturn([
            ['resultCode' => 'Pending', 'action' => null]
        ]);
        $this->paymentResponseHandler->method('formatPaymentResponse')->willReturn(['status' => 'ok-with-lines']);

        $resp = $this->adyenInitPayments->execute($this->stateData, 1);
        $this->assertJson($resp);
        $this->assertStringContainsString('ok-with-lines', $resp);
    }

    #[DataProvider('additionalInformationProvider')]
    public function testExecuteSetsAdditionalInformationFromPaymentsResponse(
        array $paymentsResponse,
        array $expectedAdditionalInformationCalls,
        array $expectedFormatPaymentResponseArgs,
        string $expectedStatus
    ): void {
        $paymentMock = $this->createMock(\Magento\Quote\Model\Quote\Payment::class);

        $this->quote->method('reserveOrderId')->willReturnSelf();
        $this->cartRepository->method('get')->willReturn($this->quote);
        $this->cartRepository->expects($this->exactly(2))->method('save')->with($this->quote);

        $this->quote->method('getStoreId')->willReturn(1);
        $this->quote->method('getReservedOrderId')->willReturn('order123');
        $this->quote->method('getPayment')->willReturn($paymentMock);

        $this->quote->method('__call')->willReturnMap([
            ['getQuoteCurrencyCode', [], 'EUR'],
            ['getSubtotalWithDiscount', [], 100.0],
        ]);

        $this->returnUrlHelper->method('getStoreReturnUrl')->willReturn('https://example.test/adyen/return');
        $this->shopperConversionId->method('getShopperConversionId')->willReturn(null);

        $pmInstance = $this->createMock(MethodInterface::class);
        $this->dataHelper->method('getMethodInstance')->with('adyen_paypal')->willReturn($pmInstance);
        $this->paymentMethodsHelper->method('getRequiresLineItems')->with($pmInstance)->willReturn(false);
        $this->lineItemsDataBuilder->method('getOpenInvoiceDataForQuote')->willReturn([]);

        $this->platformInfo->method('buildRequestHeaders')->willReturn($this->headers);
        $this->checkoutStateDataValidator->method('getValidatedAdditionalData')->willReturn(json_decode($this->stateData, true));
        $this->adyenHelper->method('formatAmount')->with(100.0, 'EUR')->willReturn(10000);
        $this->configHelper->method('getMerchantAccount')->with(1)->willReturn('TestMerchant');
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_GUEST);

        $this->transferFactory->method('create')->willReturn($this->transferMock);

        $this->transactionPaymentClient->method('placeRequest')->willReturn([
            $paymentsResponse,
        ]);

        // Capture setAdditionalInformation calls (PHPUnit 10 compatible)
        $calls = [];
        $paymentMock->expects($this->exactly(count($expectedAdditionalInformationCalls)))
            ->method('setAdditionalInformation')
            ->willReturnCallback(function (string $key, $value) use (&$calls) {
                $calls[] = [$key, $value];
                return null;
            });

        $this->paymentResponseHandler->expects($this->once())
            ->method('formatPaymentResponse')
            ->with(...$expectedFormatPaymentResponseArgs)
            ->willReturn(['status' => $expectedStatus]);

        $result = $this->adyenInitPayments->execute($this->stateData, 1);

        $this->assertJson($result);
        $this->assertStringContainsString($expectedStatus, $result);
        $this->assertSame($expectedAdditionalInformationCalls, $calls);
    }

    public static function additionalInformationProvider(): array
    {
        $action = ['type' => 'redirect', 'url' => 'https://example.test/redirect'];
        $additionalData = ['foo' => 'bar'];
        $details = ['payload' => 'abc'];

        return [
            'all fields present' => [
                'paymentsResponse' => [
                    'resultCode' => 'Authorised',
                    'pspReference' => 'PSP-123',
                    'action' => $action,
                    'additionalData' => $additionalData,
                    'details' => $details,
                ],
                'expectedAdditionalInformationCalls' => [
                    ['resultCode', 'Authorised'],
                    ['pspReference', 'PSP-123'],
                    ['action', $action],
                    ['additionalData', $additionalData],
                    ['details', $details],
                ],
                'expectedFormatPaymentResponseArgs' => ['Authorised', $action],
                'expectedStatus' => 'success',
            ],

            'only resultCode present' => [
                'paymentsResponse' => [
                    'resultCode' => 'Refused',
                    'action' => null,
                ],
                'expectedAdditionalInformationCalls' => [
                    ['resultCode', 'Refused'],
                ],
                'expectedFormatPaymentResponseArgs' => ['Refused', null],
                'expectedStatus' => 'refused',
            ],
        ];
    }

    public function testExecuteDoesNotSetAdditionalInformationWhenQuotePaymentIsNull(): void
    {
        $this->quote->method('reserveOrderId')->willReturnSelf();
        $this->cartRepository->method('get')->willReturn($this->quote);
        $this->cartRepository->expects($this->exactly(2))->method('save')->with($this->quote);

        $this->quote->method('getStoreId')->willReturn(1);
        $this->quote->method('getReservedOrderId')->willReturn('order123');
        $this->quote->method('getPayment')->willReturn(null);

        $this->quote->method('__call')->willReturnMap([
            ['getQuoteCurrencyCode', [], 'EUR'],
            ['getSubtotalWithDiscount', [], 10.0],
        ]);

        $this->returnUrlHelper->method('getStoreReturnUrl')->willReturn('https://example.test/adyen/return');
        $this->shopperConversionId->method('getShopperConversionId')->willReturn(null);

        $pmInstance = $this->createMock(MethodInterface::class);
        $this->dataHelper->method('getMethodInstance')->with('adyen_paypal')->willReturn($pmInstance);
        $this->paymentMethodsHelper->method('getRequiresLineItems')->with($pmInstance)->willReturn(false);
        $this->lineItemsDataBuilder->method('getOpenInvoiceDataForQuote')->willReturn([]);

        $this->platformInfo->method('buildRequestHeaders')->willReturn($this->headers);
        $this->checkoutStateDataValidator->method('getValidatedAdditionalData')->willReturn(json_decode($this->stateData, true));
        $this->adyenHelper->method('formatAmount')->with(10.0, 'EUR')->willReturn(1000);
        $this->configHelper->method('getMerchantAccount')->with(1)->willReturn('TestMerchant');
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_GUEST);

        $this->transferFactory->method('create')->willReturn($this->transferMock);

        $this->transactionPaymentClient->method('placeRequest')->willReturn([
            ['resultCode' => 'Pending', 'action' => null],
        ]);

        $this->paymentResponseHandler->expects($this->once())
            ->method('formatPaymentResponse')
            ->with('Pending', null)
            ->willReturn(['status' => 'no-payment-object']);

        $result = $this->adyenInitPayments->execute($this->stateData, 1);

        $this->assertJson($result);
        $this->assertStringContainsString('no-payment-object', $result);
    }

}
