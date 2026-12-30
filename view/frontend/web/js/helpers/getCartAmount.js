define([
    'Magento_Customer/js/customer-data',
    'Adyen_ExpressCheckout/js/helpers/getCartSubtotal',
    'Adyen_ExpressCheckout/js/model/virtualQuote'
], function (customerData, getCartSubtotal, virtualQuoteModel) {
    'use strict';

    // A virtual cart has no shipping step that adds the tax later, so start with the grand total
    return function () {
        const grandTotal = customerData.get('cart')()['adyen_grand_total'];

        return virtualQuoteModel().getIsVirtual(false) && grandTotal != null
            ? parseFloat(grandTotal)
            : getCartSubtotal();
    };
});
