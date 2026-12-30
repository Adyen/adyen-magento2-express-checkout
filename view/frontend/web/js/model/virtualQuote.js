define([
    'uiComponent',
    'Magento_Customer/js/customer-data',
    'ko'
], function (Component, customerData, ko) {
    'use strict';

    return Component.extend({
        defaults: {
            isVirtual: ko.observable(false).extend({ notify: 'always' })
        },

        /**
         * The product page pays its own quote, every other button pays the cart. A mini cart can be opened on
         * a product page, so each button has to ask for the quote it pays.
         * @param {Boolean} isPdp
         * @returns {Boolean}
         */
        getIsVirtual: function (isPdp) {
            return isPdp ? this.isVirtual() : this._isCartVirtual(customerData.get('cart')());
        },

        _isCartVirtual: function (cart) {
            const items = cart && Array.isArray(cart.items) ? cart.items : [];

            return items.length > 0 && items.every(function (item) {
                return item && (item.is_virtual === true || ['virtual', 'downloadable'].includes(item.product_type));
            });
        },

        /**
         * Ensures customer-data cart section is hydrated (items array exists).
         * Resolves with the latest cart payload.
         */
        _cartReady: function () {
            var cartObs = customerData.get('cart');
            return new Promise(function (resolve) {
                function ready() {
                    var cart = cartObs() || {};
                    if (Array.isArray(cart.items)) {
                        resolve(cart);
                        return true;
                    }
                    return false;
                }

                if (ready()) {
                    return;
                }

                var sub = cartObs.subscribe(function () {
                    if (ready()) {
                        sub.dispose && sub.dispose();
                    }
                });

                // kick a refresh (true = force reload)
                customerData.reload(['cart'], true);
            });
        },

        /**
         * Promise-based virtual flag setter.
         * @param {Boolean} isPdp
         * @param {Object|null} initExpressResponse
         * @returns {Promise<Boolean>}
         */
        setIsVirtual: function (isPdp, initExpressResponse) {
            var self = this;

            return new Promise(function (resolve) {
                if (isPdp && initExpressResponse && initExpressResponse.is_virtual_quote === true) {
                    self.isVirtual(true);
                    return resolve(true);
                }

                if (isPdp) {
                    self.isVirtual(false);
                    return resolve(false);
                }

                // Cart page compute from cart items (async)
                self._cartReady().then(function (cart) {
                    resolve(self._isCartVirtual(cart));
                });
            });
        }
    });
});
