define([
        'jquery',
        'uiComponent',
        'mage/translate',
        'Magento_Customer/js/customer-data',
        'Adyen_Payment/js/model/adyen-configuration',
        'Adyen_Payment/js/adyen',
        'Adyen_ExpressCheckout/js/actions/activateCart',
        'Adyen_ExpressCheckout/js/actions/applyCoupon',
        'Adyen_ExpressCheckout/js/actions/cancelCart',
        'Adyen_ExpressCheckout/js/actions/createPayment',
        'Adyen_ExpressCheckout/js/actions/getShippingMethods',
        'Adyen_ExpressCheckout/js/actions/getExpressMethods',
        'Adyen_ExpressCheckout/js/actions/getTotals',
        'Adyen_ExpressCheckout/js/actions/removeCoupon',
        'Adyen_ExpressCheckout/js/actions/setShippingInformation',
        'Adyen_ExpressCheckout/js/actions/setBillingAddress',
        'Adyen_ExpressCheckout/js/actions/setTotalsInfo',
        'Adyen_ExpressCheckout/js/helpers/formatAmount',
        'Adyen_ExpressCheckout/js/helpers/getApplePayCouponError',
        'Adyen_ExpressCheckout/js/helpers/getApplePayStyles',
        'Adyen_ExpressCheckout/js/helpers/getCartAmount',
        'Adyen_ExpressCheckout/js/helpers/getCartSubtotal',
        'Adyen_ExpressCheckout/js/helpers/getExtensionAttributes',
        'Adyen_ExpressCheckout/js/helpers/getPaymentMethod',
        'Adyen_ExpressCheckout/js/helpers/getPdpForm',
        'Adyen_ExpressCheckout/js/helpers/getPdpPriceBox',
        'Adyen_ExpressCheckout/js/helpers/getSupportedNetworks',
        'Adyen_ExpressCheckout/js/helpers/isConfigSet',
        'Adyen_ExpressCheckout/js/helpers/getRegionId',
        'Adyen_ExpressCheckout/js/helpers/redirectToSuccess',
        'Adyen_ExpressCheckout/js/helpers/setExpressMethods',
        'Adyen_ExpressCheckout/js/helpers/validatePdpForm',
        'Adyen_ExpressCheckout/js/model/config',
        'Adyen_ExpressCheckout/js/model/countries',
        'Adyen_ExpressCheckout/js/model/totals',
        'Adyen_ExpressCheckout/js/model/currency',
        'Adyen_ExpressCheckout/js/helpers/getCurrentPage',
        'Adyen_ExpressCheckout/js/model/virtualQuote',
        'Adyen_Payment/js/helper/currencyHelper'
    ],
    function (
        $,
        Component,
        $t,
        customerData,
        AdyenConfiguration,
        AdyenWeb,
        activateCart,
        applyCoupon,
        cancelCart,
        createPayment,
        getShippingMethods,
        getExpressMethods,
        getTotals,
        removeCoupon,
        setShippingInformation,
        setBillingAddress,
        setTotalsInfo,
        formatAmount,
        getApplePayCouponError,
        getApplePayStyles,
        getCartAmount,
        getCartSubtotal,
        getExtensionAttributes,
        getPaymentMethod,
        getPdpForm,
        getPdpPriceBox,
        getSupportedNetworks,
        isConfigSet,
        getRegionId,
        redirectToSuccess,
        setExpressMethods,
        validatePdpForm,
        configModel,
        countriesModel,
        totalsModel,
        currencyModel,
        getCurrentPage,
        virtualQuoteModel,
        currencyHelper
    ) {
        'use strict';

        return Component.extend({
            defaults: {
                shippingMethods: {},
                isProductView: false,
                maskedId: null,
                applePayComponent: null,
                applePayMerchantName: null,
                isCouponChanged: false,
                lastTotal: null,
                billingAddress: null,
                currency: null
            },

            toAmountString: function (val) {
                const n = Number(val);
                return Number.isFinite(n) ? n.toFixed(2) : '0.00';
            },

            initialize: async function (config, element) {
                this._super();

                configModel().setConfig(config);
                countriesModel().setCountries(config.countries);

                this.isProductView = config.isProductView;

                // If express methods is not set then set it.
                if (this.isProductView) {
                    const response = await getExpressMethods().getRequest(element);
                    await virtualQuoteModel().setIsVirtual(true, response);

                    const cart = customerData.get('cart');

                    cart.subscribe(function () {
                        this.reloadApplePayButton(element);
                    }.bind(this));

                    setExpressMethods(response);
                    totalsModel().setTotal(response.totals.grand_total);
                    currencyModel().setCurrency(response.totals.quote_currency_code);

                    const $priceBox = getPdpPriceBox();
                    const pdpForm = getPdpForm(element);

                    $priceBox.on('priceUpdated', async function () {
                        const isValid = new Promise((resolve, reject) => {
                            return validatePdpForm(resolve, reject, pdpForm, true);
                        });

                        isValid
                            .then(async function () {
                                this.reloadApplePayButton(element);
                            }.bind(this))
                            .catch(function (error) {
                                console.log(error);
                            });
                    }.bind(this));

                    let applePaymentMethod = await getPaymentMethod('applepay', this.isProductView);

                    if (!isConfigSet(applePaymentMethod, ['merchantId', 'merchantName'])) {
                        return;
                    }

                    this.initialiseApplePayComponent(applePaymentMethod, element);
                } else {
                    let applePaymentMethod = await getPaymentMethod('applepay', this.isProductView);
                    await virtualQuoteModel().setIsVirtual(false);

                    if (!applePaymentMethod) {
                        const cart = customerData.get('cart');
                        cart.subscribe(function () {
                            this.reloadApplePayButton(element);
                        }.bind(this));
                    } else {
                        if (!isConfigSet(applePaymentMethod, ['merchantId', 'merchantName'])) {
                            console.log('Required configuration for Apple Pay is missing.');
                            return;
                        }
                        this.initialiseApplePayComponent(applePaymentMethod, element);
                    }
                }
            },

            initialiseApplePayComponent: async function (applePaymentMethod, element) {
                const config = configModel().getConfig();
                const adyenData = window.adyenData;
                let currentPage = getCurrentPage(this.isProductView, element);
                this.applePayMerchantName = applePaymentMethod.configuration.merchantName;

                const adyenCheckoutComponent = await window.AdyenWeb.AdyenCheckout({
                    locale: config.locale,
                    environment: config.checkoutenv,
                    countryCode: config.countryCode,
                    analytics: {
                        analyticsData: {
                            applicationInfo: {
                                merchantApplication: {
                                    name: adyenData['merchant-application-name'],
                                    version: adyenData['merchant-application-version']
                                },
                                externalPlatform: {
                                    name: adyenData['external-platform-name'],
                                    version: adyenData['external-platform-version']
                                }
                            }
                        }
                    },
                    risk: {
                        enabled: false
                    },
                    clientKey: AdyenConfiguration.getClientKey()
                });
                const applePayConfiguration = this.getApplePayConfiguration(applePaymentMethod, element);

                if (this.isProductView) {
                    applePayConfiguration.currencyCode = currencyModel().getCurrency();
                    applePayConfiguration.amount.currency = currencyModel().getCurrency();
                }

                this.applePayComponent = await window.AdyenWeb.createComponent(
                    'applepay',
                    adyenCheckoutComponent,
                    applePayConfiguration
                );

                this.applePayComponent
                    .isAvailable()
                    .then(() => {
                        this.onAvailable(element);
                    })
                    .catch((e) => {
                        this.onNotAvailable(element);
                    });
            },

            /**
             * @param {HTMLElement} element
             */
            onNotAvailable: function (element) {
                console.log('Apple pay is unavailable.');
                $(element).remove();
            },

            /**
             * @param {HTMLElement} element
             */
            onAvailable: function (element) {
                element.style.display = 'block';
                this.applePayComponent.mount(element);
            },

            unmountApplePay: function () {
                if (this.applePayComponent) {
                    this.applePayComponent.unmount();
                }
            },

            reloadApplePayButton: async function (element) {
                const applePaymentMethod = await getPaymentMethod('applepay', this.isProductView);

                if (this.isProductView) {
                    const pdpResponse = await getExpressMethods().getRequest(element);

                    await virtualQuoteModel().setIsVirtual(true, pdpResponse);
                    setExpressMethods(pdpResponse);
                    totalsModel().setTotal(pdpResponse.totals.grand_total);
                } else {
                    await virtualQuoteModel().setIsVirtual(false);
                }

                this.unmountApplePay();

                if (!isConfigSet(applePaymentMethod, ['merchantId', 'merchantName'])) {
                    return;
                }

                this.initialiseApplePayComponent(applePaymentMethod, element);
            },

            getApplePayConfiguration: function (applePaymentMethod, element) {
                const applePayStyles = getApplePayStyles();
                const config = configModel().getConfig();
                const countryCode = config.countryCode === 'UK' ? 'GB' :  config.countryCode;
                const pdpForm = getPdpForm(element);
                const isVirtual = virtualQuoteModel().getIsVirtual(this.isProductView);
                let currency;
                let applepayBaseConfiguration;
                const currentPage = getCurrentPage(this.isProductView, element);

                if (this.isProductView) {
                    currency = currencyModel().getCurrency();
                } else {
                    const cartData =  customerData.get('cart');
                    const adyenMethods = cartData()['adyen_payment_methods'];
                    const paymentMethodExtraDetails = adyenMethods.paymentMethodsExtraDetails[applePaymentMethod.type];
                    currency = paymentMethodExtraDetails.configuration.amount.currency;
                }

                this.currency = currency;

                applepayBaseConfiguration = {
                    countryCode: countryCode,
                    currencyCode: currency,
                    totalPriceLabel: this.applePayMerchantName,
                    totalPriceStatus: isVirtual ? 'pending' : 'final',
                    configuration: {
                        domainName: window.location.hostname,
                        merchantId: applePaymentMethod.configuration.merchantId,
                        merchantName: config?.merchantAccount ?? $t('Grand Total'),
                    },
                    amount: {
                        value: this.isProductView
                            ? currencyHelper.formatAmount(
                                totalsModel().getTotal(),
                                currency
                            )
                            : currencyHelper.formatAmount(
                                getCartAmount(),
                                currency
                            ),
                        currency: currency
                    },
                    isExpress: true,
                    expressPage: currentPage,
                    supportedNetworks: getSupportedNetworks(),
                    merchantCapabilities: ['supports3DS'],
                    requiredShippingContactFields: ['postalAddress', 'name', 'email', 'phone'],
                    requiredBillingContactFields: ['postalAddress', 'name'],
                    shippingMethods: [],
                    supportsCouponCode: true,
                    onCouponCodeChanged: this.onCouponCodeChanged.bind(this),
                    onAuthorized: this.onAuthorized.bind(this),
                    onSubmit: (state, component, actions) => this.onSubmit(state, component, actions),
                    onClick: (resolve, reject) => {
                        this.resetSessionState();
                        validatePdpForm(resolve, reject, pdpForm);
                    },
                    onError: () => this.onApplePayError(),
                    ...applePayStyles
                };

                if (isVirtual) {
                    applepayBaseConfiguration.onPaymentMethodSelected = this.onPaymentMethodSelect.bind(this);
                } else {
                    applepayBaseConfiguration.onShippingContactSelected = this.onShippingContactSelect.bind(this);
                    applepayBaseConfiguration.onShippingMethodSelected = this.onShippingMethodSelect.bind(this);
                }

                return applepayBaseConfiguration;
            },

            /**
             * The tax of a virtual quote depends on the billing address, so the total stays pending until Apple Pay
             * shares the billing contact of the selected card.
             */
            onPaymentMethodSelect: async function (resolve, reject, event) {
                const contact = event && event.paymentMethod && event.paymentMethod.billingContact;

                this.billingAddress = null;

                try {
                    if (contact && contact.countryCode) {
                        const countryId = contact.countryCode.toUpperCase();

                        await activateCart(this.isProductView);
                        this.billingAddress = {
                            countryId: countryId,
                            region: contact.administrativeArea,
                            regionId: getRegionId(countryId, contact.administrativeArea),
                            postcode: contact.postalCode
                        };
                        resolve(await this._getVirtualUpdate());
                        return;
                    }
                } catch (e) {
                    this.billingAddress = null;
                    console.error('Adyen ApplePay: Unable to update the total for the billing address', e);
                }

                resolve({
                    newTotal: {
                        type: 'pending',
                        label: this.applePayMerchantName,
                        amount: this._getFallbackTotal()
                    }
                });
            },

            _getVirtualUpdate: async function () {
                let totals = this.billingAddress
                    ? await setTotalsInfo({ addressInformation: { address: this.billingAddress } }, this.isProductView)
                    : await getTotals(this.isProductView);

                // The cart is charged in the currency of the sheet, which can be the base currency
                if (totals.quote_currency_code !== this.currency && totals.base_currency_code === this.currency) {
                    totals = {
                        grand_total: totals.base_grand_total,
                        subtotal: totals.base_subtotal,
                        tax_amount: totals.base_tax_amount,
                        discount_amount: totals.base_discount_amount
                    };
                }

                return new Promise((resolve) => {
                    this.afterSetTotalsInfo(totals, null, this.isProductView, resolve);
                });
            },

            _getTotalType: function () {
                return virtualQuoteModel().getIsVirtual(this.isProductView) && !this.billingAddress
                    ? 'pending'
                    : 'final';
            },

            _getFallbackTotal: function () {
                return this.lastTotal !== null
                    ? this.lastTotal
                    : this.toAmountString(this.isProductView ? totalsModel().getTotal() : getCartAmount());
            },

            onShippingContactSelect: function (resolve, reject, event) {
                let self = this;

                // Get the address.
                let address = event.shippingContact,
                    // Create a payload.
                    payload = {
                        address: {
                            city: address.locality,
                            region: address.administrativeArea,
                            country_id: address.countryCode.toUpperCase(),
                            postcode: address.postalCode,
                            save_in_address_book: 0
                        }
                    };

                self.shippingAddress = payload.address;

                activateCart(this.isProductView)
                    .then(() => getShippingMethods(payload, this.isProductView))
                    .then((result) => {
                        // Stop if no shipping methods.
                        if (result.length === 0) {
                            console.info('There are no shipping methods available for you right now. Please try again or use an alternative payment method.');
                            reject({
                                newTotal: {
                                    label: this.applePayMerchantName,
                                    amount: this.isProductView
                                        ? formatAmount(totalsModel().getTotal() * 100)
                                        : formatAmount(getCartSubtotal() * 100),
                                },
                                errors: [new ApplePayError('addressUnserviceable')],
                            });                        }
                        let shippingMethods = [];

                        self.shippingMethods = {};
                        // Format shipping methods array.
                        for (let i = 0; i < result.length; i++) {
                            if (typeof result[i].method_code !== 'string') {
                                continue;
                            }
                            let method = {
                                identifier: result[i].method_code,
                                label: result[i].method_title,
                                detail: result[i].carrier_title ? result[i].carrier_title : '',
                                amount: this.toAmountString(result[i].price_incl_tax ?? result[i].amount)
                            };

                            // Add method object to array.
                            shippingMethods.push(method);
                            self.shippingMethods[result[i].method_code] = result[i];
                            if (!self.shippingMethod) {
                                self.shippingMethod = result[i].method_code;
                            }
                        }

                        let address = {
                            'countryId': self.shippingAddress.country_id,
                            'region': self.shippingAddress.region,
                            'regionId': getRegionId(self.shippingAddress.country_id, self.shippingAddress.region),
                            'postcode': self.shippingAddress.postcode
                        };

                        // Create payload to get totals
                        let totalsPayload = {
                            'addressInformation': {
                                'address': address,
                                'shipping_method_code': self.shippingMethods[shippingMethods[0].identifier].method_code,
                                'shipping_carrier_code': self.shippingMethods[shippingMethods[0].identifier].carrier_code
                            }
                        };

                        // Create payload to update quote
                        let shippingInformationPayload = {
                            'addressInformation': {
                                'shipping_address': address,
                                'shipping_method_code': self.shippingMethods[shippingMethods[0].identifier].method_code,
                                'shipping_carrier_code': self.shippingMethods[shippingMethods[0].identifier].carrier_code
                            }
                        };

                        setShippingInformation(shippingInformationPayload, self.isProductView).then(() => {
                            setTotalsInfo(totalsPayload, self.isProductView)
                                .done((response) => {
                                    self.afterSetTotalsInfo(response, shippingMethods, self.isProductView, resolve);
                                })
                                .fail((e) => this._onGetTotalsError(e, reject));
                        });
                    });
            },

            onShippingMethodSelect: function (resolve, reject, event) {
                let self = this;
                let shippingMethod = event && event.shippingMethod;

                // Fallback to the first known method if the event is missing anything
                if (!shippingMethod || !self.shippingMethods || !self.shippingMethods[shippingMethod.identifier]) {
                    const firstKey = self.shippingMethods && Object.keys(self.shippingMethods)[0];
                    if (!firstKey) {
                        reject($t('No shipping methods available.'));
                        return;
                    }
                    shippingMethod = {
                        identifier: firstKey,
                        amount: self.shippingMethods[firstKey].price_incl_tax ?? self.shippingMethods[firstKey].amount
                    };
                }

                const address = {
                    countryId: self.shippingAddress.country_id,
                    region: self.shippingAddress.region,
                    regionId: getRegionId(self.shippingAddress.country_id, self.shippingAddress.region),
                    postcode: self.shippingAddress.postcode
                };

                const totalsPayload = {
                    addressInformation: {
                        address: address,
                        shipping_method_code: self.shippingMethods[shippingMethod.identifier].method_code,
                        shipping_carrier_code: self.shippingMethods[shippingMethod.identifier].carrier_code
                    }
                };

                const shippingInformationPayload = {
                    addressInformation: {
                        shipping_method_code: self.shippingMethods[shippingMethod.identifier].method_code,
                        shipping_carrier_code: self.shippingMethods[shippingMethod.identifier].carrier_code,
                        shipping_address: address
                    }
                };

                setShippingInformation(shippingInformationPayload, this.isProductView).then(() => {
                    setTotalsInfo(totalsPayload, self.isProductView)
                        .done((response) => {
                            // this ensures newTotal/newLineItems are valid and well-formed
                            self.afterSetTotalsInfo(response, shippingMethod, self.isProductView, resolve);
                        }).fail((e) => this._onGetTotalsError(e, reject));
                });
            },

            afterSetTotalsInfo: function (response, shippingMethod, isPdp, resolve) {
                // Guard against missing/NaN totals
                const grandTotal = this.toAmountString(response && response.grand_total);
                const subtotal   = this.toAmountString(response && response.subtotal);
                // Shipping tax is already included in the shipping line
                const tax        = this.toAmountString(response && response.tax_amount - (response.shipping_tax_amount || 0));
                const discount   = this.toAmountString(response && response.discount_amount);

                const update = {
                    newTotal: {
                        type: this._getTotalType(),
                        label: this.applePayMerchantName,
                        amount: grandTotal
                    },
                    newLineItems: [
                        { type: 'final', label: $t('Subtotal'), amount: subtotal }
                    ]
                };

                this.lastTotal = grandTotal;

                if (Number(discount) !== 0) {
                    update.newLineItems.push({
                        type: 'final',
                        label: $t('Discount'),
                        amount: discount
                    });
                }

                // If the shipping methods is an array, pass them all and use the first one for line items
                if (Array.isArray(shippingMethod)) {
                    update.newShippingMethods = shippingMethod;
                    shippingMethod = shippingMethod[0]; // first item becomes the selected one
                }

                if (shippingMethod) {
                    update.newLineItems.push({
                        type: 'final',
                        label: $t('Shipping'),
                        amount: this.toAmountString(shippingMethod.amount)
                    });
                }

                // tax line (only if > 0.00)
                if (Number(tax) > 0) {
                    update.newLineItems.push({
                        type: this._getTotalType(),
                        label: $t('Tax'),
                        amount: tax
                    });
                }

                // store identifier defensively (if present)
                if (shippingMethod && shippingMethod.identifier) {
                    this.shippingMethod = shippingMethod.identifier;
                }

                resolve(update);
            },

            resetSessionState: function () {
                this.isCouponChanged = false;
                this.lastTotal = null;
                this.shippingAddress = null;
                this.billingAddress = null;
            },

            onCouponCodeChanged: async function (resolve, reject, event) {
                const couponCode = ((event && event.couponCode) || '').trim();
                let couponError = null;

                this.isCouponChanged = true;

                try {
                    await activateCart(this.isProductView);
                } catch (e) {
                    this._onCouponCodeUpdateError(e, reject);
                    return;
                }

                try {
                    if (couponCode) {
                        await applyCoupon(couponCode, this.isProductView);
                    } else {
                        await removeCoupon(this.isProductView);
                    }
                } catch (e) {
                    couponError = e;
                }

                // A rejected coupon also clears the previously applied one, so totals are always re-read.
                try {
                    const update = await this._getCouponCodeUpdate();

                    if (couponError) {
                        update.errors = [getApplePayCouponError(couponError)];
                        reject(update);
                        return;
                    }

                    resolve(update);
                } catch (e) {
                    this._onCouponCodeUpdateError(e, reject, couponError);
                }
            },

            _getCouponCodeUpdate: async function () {
                if (virtualQuoteModel().getIsVirtual(this.isProductView)) {
                    return this._getVirtualUpdate();
                }

                if (!this.shippingAddress) {
                    const totals = await getTotals(this.isProductView);

                    return new Promise((resolve) => {
                        this.afterSetTotalsInfo(totals, null, this.isProductView, resolve);
                    });
                }

                const result = await getShippingMethods({ address: this.shippingAddress }, this.isProductView);
                const shippingMethods = [];

                this.shippingMethods = {};

                (result || []).forEach((method) => {
                    if (typeof method.method_code !== 'string') {
                        return;
                    }

                    const appleMethod = {
                        identifier: method.method_code,
                        label: method.method_title,
                        detail: method.carrier_title ? method.carrier_title : '',
                        amount: this.toAmountString(method.price_incl_tax ?? method.amount)
                    };

                    // Apple Pay treats the first method as selected, so keep the shopper's choice first.
                    if (method.method_code === this.shippingMethod) {
                        shippingMethods.unshift(appleMethod);
                    } else {
                        shippingMethods.push(appleMethod);
                    }

                    this.shippingMethods[method.method_code] = method;
                });

                if (shippingMethods.length === 0) {
                    throw new Error('No shipping methods available after coupon code change.');
                }

                const selectedMethod = this.shippingMethods[shippingMethods[0].identifier];
                const address = {
                    countryId: this.shippingAddress.country_id,
                    region: this.shippingAddress.region,
                    regionId: getRegionId(this.shippingAddress.country_id, this.shippingAddress.region),
                    postcode: this.shippingAddress.postcode
                };

                await setShippingInformation({
                    addressInformation: {
                        shipping_address: address,
                        shipping_method_code: selectedMethod.method_code,
                        shipping_carrier_code: selectedMethod.carrier_code
                    }
                }, this.isProductView);

                const totals = await setTotalsInfo({
                    addressInformation: {
                        address: address,
                        shipping_method_code: selectedMethod.method_code,
                        shipping_carrier_code: selectedMethod.carrier_code
                    }
                }, this.isProductView);

                return new Promise((resolve) => {
                    this.afterSetTotalsInfo(totals, shippingMethods, this.isProductView, resolve);
                });
            },

            _onCouponCodeUpdateError: function (error, reject, couponError) {
                console.error('Adyen ApplePay: Unable to update the coupon code', error);

                reject({
                    newTotal: {
                        type: this._getTotalType(),
                        label: this.applePayMerchantName,
                        amount: this._getFallbackTotal()
                    },
                    errors: [
                        couponError
                            ? getApplePayCouponError(couponError)
                            : new ApplePayError(
                                'unknown',
                                undefined,
                                $t('We\'re unable to fetch the cart totals for you. Please try an alternative payment method.')
                            )
                    ]
                });
            },

            onApplePayError: async function () {
                const isCouponChanged = this.isCouponChanged;

                this.isCouponChanged = false;

                // The PDP quote is reused by the next session, so the coupon must not outlive this one.
                if (isCouponChanged && this.isProductView) {
                    try {
                        await removeCoupon(true);
                    } catch (e) {
                        console.error('Adyen ApplePay: Unable to remove the coupon code', e);
                    }
                }

                try {
                    await cancelCart(this.isProductView);
                } catch (e) {
                    console.error('Adyen ApplePay: Unable to cancel the cart', e);
                }

                if (!isCouponChanged || this.isProductView) {
                    return;
                }

                if ($('.cart-container').length > 0) {
                    window.location.reload();
                    return;
                }

                customerData.reload(['cart'], true);
            },

            onAuthorized: async function (data, actions) {
                const isVirtual = await virtualQuoteModel().getIsVirtual(this.isProductView);
                const event = data && data.authorizedEvent;
                if (!event || !event.payment) {
                    console.error('Adyen ApplePay: authorizedEvent missing');
                    actions.reject();
                    return;
                }

                try {
                    const shippingContact = event.payment.shippingContact || {};
                    const billingContact  = event.payment.billingContact  || {};

                    // 1) Build and stash the /payments payload for onSubmit
                    const componentData = this.applePayComponent.data;
                    const postData = {
                        email: shippingContact.emailAddress,
                        paymentMethod: {
                            method: 'adyen_applepay',
                            additional_data: {
                                brand_code: 'applepay',
                                stateData: JSON.stringify(componentData),
                                frontendType: 'default'
                            },
                            extension_attributes: getExtensionAttributes(event.payment)
                        }
                    };
                    if (window.checkout && window.checkout.agreementIds) {
                        postData.paymentMethod.extension_attributes = {
                            agreement_ids: window.checkout.agreementIds
                        };
                    }
                    this._applePayPostData = postData;

                    // 2) Prepare billing (and shipping for non-virtual), then resolve
                    const billingAddressPayload = {
                        address: {
                            'email': shippingContact.emailAddress,
                            'telephone': shippingContact.phoneNumber,
                            'firstname': billingContact.givenName,
                            'lastname': billingContact.familyName,
                            'street': billingContact.addressLines,
                            'city': billingContact.locality,
                            'region': billingContact.administrativeArea,
                            'region_id': getRegionId(
                                (billingContact.countryCode || '').toUpperCase(),
                                billingContact.administrativeArea
                            ),
                            'region_code': null,
                            'country_id': (billingContact.countryCode || '').toUpperCase(),
                            'postcode': billingContact.postalCode,
                            'same_as_billing': 0,
                            'customer_address_id': 0,
                            'save_in_address_book': 0
                        },
                        'useForShipping': false
                    };

                    activateCart(this.isProductView).then(() => {
                        setBillingAddress(billingAddressPayload, this.isProductView).done(() => {
                            if (isVirtual) {
                                // Done preparing – move to onSubmit
                                actions.resolve();
                                return;
                            }

                            const shippingInformationPayload = {
                                'addressInformation': {
                                    'shipping_address': {
                                        'email': shippingContact.emailAddress,
                                        'telephone': shippingContact.phoneNumber,
                                        'firstname': shippingContact.givenName,
                                        'lastname': shippingContact.familyName,
                                        'street': shippingContact.addressLines,
                                        'city': shippingContact.locality,
                                        'region': shippingContact.administrativeArea,
                                        'region_id': getRegionId(
                                            shippingContact.countryCode.toUpperCase(),
                                            shippingContact.administrativeArea
                                        ),
                                        'region_code': null,
                                        'country_id': shippingContact.countryCode.toUpperCase(),
                                        'postcode': shippingContact.postalCode,
                                        'same_as_billing': 0,
                                        'customer_address_id': 0,
                                        'save_in_address_book': 0
                                    },
                                    'shipping_method_code': this.shippingMethods[this.shippingMethod].method_code,
                                    'shipping_carrier_code': this.shippingMethods[this.shippingMethod].carrier_code,
                                    'extension_attributes': getExtensionAttributes(event.payment)
                                }
                            };

                            setShippingInformation(shippingInformationPayload, this.isProductView)
                                .done(() => actions.resolve())
                                .fail((e) => {
                                    console.error('Adyen ApplePay Unable to set shipping information', e);
                                    actions.reject();
                                });
                        });
                    });
                } catch (e) {
                    console.error('Adyen ApplePay onAuthorized error', e);
                    actions.reject();
                }
            },

            onSubmit: function (state, component, actions) {
                if (!this._applePayPostData) {
                    console.error('Adyen ApplePay: missing post data for /payments.');
                    actions.reject();
                    return;
                }

                createPayment(JSON.stringify(this._applePayPostData), this.isProductView)
                    .done((res) => {
                        redirectToSuccess();
                        actions.resolve(window.ApplePaySession.STATUS_SUCCESS);
                    })
                    .fail((err) => {
                        this._onPlaceOrderError('payment', err);
                        actions.reject(window.ApplePaySession.STATUS_FAILURE);
                    });
            },

            /**
             * @param {*} error
             * @param {function} reject
             * @private
             */
            _onGetTotalsError: function (error, reject) {
                reject({
                    status: window.ApplePaySession.STATUS_FAILURE,
                });

                console.error('Adyen ApplePay: Unable to get totals', error);
                this._displayError($t('We\'re unable to fetch the cart totals for you. Please try an alternative payment method.'));
            },

            /**
             * @param {string} step
             * @param {*} error
             * @param {function} reject
             * @private
             */
            _onPlaceOrderError: function(step, error) {
                console.error(
                    `Adyen ApplePay: Unable to take payment, something went wrong during ${step} step.`,
                    error,
                );

                const errorMessage = error?.responseJSON.message ?? $t('Your payment failed, Please try again later');
                this._displayError(errorMessage);
            },

            /**
             * @see https://magento.stackexchange.com/questions/237959/how-to-use-javascript-to-display-page-messages
             * @param {string} error
             * @private
             */
            _displayError: function (error) {
                setTimeout(() => {
                    customerData.set('messages', {
                        messages: [{
                            text: error,
                            type: 'error',
                        }],
                    });

                    window.scrollTo({ top: 0, behavior: 'smooth' });
                }, 1000);
            }
        });
    }
);
