const STATUS_SUCCESS = 200;
const STATUS_ERROR = 400;
const EU_COUNTRIES = [
  'AT',
  'BE',
  'BG',
  'CY',
  'CZ',
  'DE',
  'DK',
  'EE',
  'ES',
  'FI',
  'FR',
  'GB',
  'GR',
  'HR',
  'HU',
  'IE',
  'IT',
  'LT',
  'LU',
  'LV',
  'MT',
  'NL',
  'PL',
  'PT',
  'RO',
  'SE',
  'SI',
  'SK',
];
define([
  'underscore',
  'ko',
  'mage/url',
  'Magento_Checkout/js/model/quote',
  'Magento_Checkout/js/model/url-builder',
],
function(
  _,
  ko,
  mageUrl,
  quote,
  urlBuilder
) {
  'use strict';

  const Model = {
    configuration: ko.observable(null),

    /**
     * Bind the observer to this model.
     */
    rates: null,

    /**
     * The allowed and present shipping methods for which the delivery options would be shown.
     */
    allowedShippingMethods: ko.observableArray([]),

    /**
     * Whether the delivery options will be shown or not.
     */
    hasDeliveryOptions: ko.observable(false),

    /**
     * The country code.
     */
    countryId: ko.observable(null),

    /**
     * Best package type.
     */
    bestPackageType: null,
    carrierCode: 'myparcel', // default, may be overridden by carrierCode in configuration

    /**
     * Initialize by requesting the MyParcel settings configuration from Magento.
     */
    initialize: function() {
      Model.compute = ko.computed(function() {
        const configuration = Model.configuration();
        const rates = Model.rates();

        if (!configuration || !rates.length) {
          return false;
        }

        // necessary vor updateAllowedShippingMethods()
        if (configuration.carrierCode) Model.carrierCode = configuration.carrierCode;

        // the object with information that we need
        return {configuration: configuration, rates: rates};
      });

      Model.compute.subscribe(function(objectWithInformation) {
        if (!objectWithInformation) {
          return;
        }

        updateAllowedShippingMethods();
      });

      Model.compute.subscribe(_.debounce(Model.hideShippingMethods));
      Model.allowedShippingMethods.subscribe(_.debounce(updateHasDeliveryOptions));
      // The server leaves the MyParcel rate out when no carrier is offered, so new rates can switch the widget.
      Model.rates.subscribe(_.debounce(updateHasDeliveryOptions));

      Model.countryId(quote.shippingAddress().countryId);
      doRequest(Model.getDeliveryOptionsConfig, {onSuccess: Model.onInitializeSuccess});

      function reloadConfig() {
        const shippingAddress = quote.shippingAddress();

        if (shippingAddress.countryId !== Model.countryId()) {
          doRequest(Model.getDeliveryOptionsConfig, {onSuccess: Model.onReFetchDeliveryOptionsConfig});
        }

        Model.countryId(shippingAddress.countryId);
      }
      quote.billingAddress.subscribe(reloadConfig);
      quote.shippingAddress.subscribe(reloadConfig);

      // The delivery costs matrix can price by order amount, so a discount code changes the prices.
      let subtotalAfterDiscount = getSubtotalAfterDiscount(quote.totals());
      quote.totals.subscribe(function(totals) {
        const newSubtotalAfterDiscount = getSubtotalAfterDiscount(totals);

        if (newSubtotalAfterDiscount === subtotalAfterDiscount) {
          return;
        }

        subtotalAfterDiscount = newSubtotalAfterDiscount;
        doRequest(Model.getDeliveryOptionsConfig, {onSuccess: Model.onReFetchDeliveryOptionsConfig});
      });
    },

    onReFetchDeliveryOptionsConfig: function(response) {
      const configuration = response[0].data;
      Model.bestPackageType = configuration.config.packageType;
      Model.setDeliveryOptionsConfig(configuration);
    },

    /**
     * Fill in the configuration, hide shipping methods and update the allowedShippingMethods array.
     *
     * @param {Array} response - Response from request.
     */
    onInitializeSuccess: function(response) {
      Model.onReFetchDeliveryOptionsConfig(response);
    },

    /**
     * Search the rates for the given carrier code.
     *
     * @param {string} carrierCode - Carrier code to search for.
     *
     * @returns {Object} - The found rate, if any.
     */
    findOriginalRateByCarrierCode: function(carrierCode) {
      return Model.rates().find(function(rate) {
        return rate.carrier_code === carrierCode;
      });
    },

    /**
     * Hide the shipping methods the delivery options should replace.
     */
    hideShippingMethods: function() {
      const row = Model.rowElement();

      if (row && Model.hasDeliveryOptions()) {
        row.setAttribute('hidden', 'hidden');
      }

      if (Model.configuration().useFreeShipping) {
        const free = document.getElementById('label_method_freeshipping_freeshipping');
        free && free.parentElement && free.parentElement.setAttribute('hidden', 'hidden');
      }
    },

    rowElement: function() {
      const rate = Model.findOriginalRateByCarrierCode(Model.carrierCode) || {},
          cell = document.getElementById(`label_method_${rate.method_code}_${rate.carrier_code}`);

      if (!cell) {
        return null;
      }

      return cell.parentElement; // or cell.closest('tr');? who knows how this is structured in different checkouts?
    },

    /**
     * Execute the delivery_options request to retrieve the settings object.
     *
     * @returns {XMLHttpRequest}
     */
    getDeliveryOptionsConfig: function() {
      return sendRequest(
        urlBuilder.createUrl('/delivery_options/config', {}),
        'POST',
        JSON.stringify({shippingAddress: [quote.shippingAddress()]})
      );
    },

    /**
     * This method reads the countryId from the checkout form select list country_id, this is Magento standard.
     * There may be checkout plugins without country_id, which we do not support fully
     *
     * @param {String} carrier
     * @returns {XMLHttpRequest}
     */
    calculatePackageType: function(carrier) {
      return sendRequest(
        urlBuilder.createUrl('/package_type', {}),
        'GET',
        {
          carrier: carrier,
          countryCode: Model.resolveCountryId(Model.countryId()),
        }
      );
    },

    /**
     * Returns the country id from the checkout form select list country_id, this is Magento standard.
     * If the element is not shown or present, the fallbackCountryId will be returned.
     * @param fallbackCountryId
     * @returns {*}
     */
    resolveCountryId: function(fallbackCountryId) {
      function isVisible(el) {
        return !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length);
      }
      const list = document.querySelector('[name="country_id"]');

      return (list && isVisible(list)) ? list.options[list.selectedIndex].value : fallbackCountryId;
    },

    /**
     * Execute the shipping_methods request to convert delivery options to a shipping method id.
     *
     * @param {Object} deliveryOptions - Delivery options data.
     * @param {Object} handlers - Object with handlers to run on different outcomes of the request.
     */
    convertDeliveryOptionsToShippingMethod: function(deliveryOptions, handlers) {
      doRequest(
        function() {
          return sendRequest(
            urlBuilder.createUrl('/shipping_methods', {}),
            'POST',
            JSON.stringify({deliveryOptions: [deliveryOptions]})
          );
        }, handlers
      );
    },

    /**
     * @param {Object} data - Update MyParcelConfig.
     */
    setDeliveryOptionsConfig: function(data) {
      data.config.packageType = Model.bestPackageType;
      window.MyParcelConfig = data;
      Model.configuration(data);
    },

    /**
     * @param {String} carrier
     */
    updatePackageType: function(carrier) {
      doRequest(function() {
        return Model.calculatePackageType(carrier);
      },
      {
        onSuccess: function(response) {
          Model.bestPackageType = response;
        },
      });
    },
  };

  return Model;

  /**
   * Subtotal incl. tax minus item discounts: only a change detector, the backend computes the amount the matrix compares.
   * Shipping is left out, so choosing a delivery option does not fetch the prices again.
   *
   * @param {Object|null} totals - Totals of the quote.
   * @returns {number|null}
   */
  function getSubtotalAfterDiscount(totals) {
    if (!totals) {
      return null;
    }

    return (totals.items || []).reduce(function(amount, item) {
      return amount - Number(item.discount_amount || 0);
    }, Number(totals.subtotal_incl_tax || 0));
  }

  function updateAllowedShippingMethods() {
    // if the shipping methods are not yet loaded in the DOM, try again shortly
    if (!document.getElementById('checkout-shipping-method-load')) {
      setTimeout(updateAllowedShippingMethods, 151);
      return;
    }

    Model.allowedShippingMethods([Model.carrierCode]);
  }

  function updateHasDeliveryOptions() {
    let isAllowed = false;

    Model.allowedShippingMethods().forEach(function(carrierCode) {
      const rate = Model.findOriginalRateByCarrierCode(carrierCode);
      if (rate && rate.available) {
        isAllowed = true;
      }
    });
    Model.hasDeliveryOptions(isAllowed);
  }

  /**
   * Request function. Executes a request and given handlers.
   *
   * @param {Function} request - The request to execute.
   * @param {Object} handlers - Object with handlers to run on different outcomes of the request.
   * @property {Function} handlers.onSuccess - Function to run on Success handler.
   * @property {Function} handlers.onError - Function to run on Error handler.
   * @property {Function} handlers.always - Function to always run.
   */
  function doRequest(request, handlers) {
    /**
     * Execute a given handler by name if it exists in handlers.
     *
     * @param {String} handlerName - Name of the handler to check for.
     * @param {*?} params - Parameters to pass to the handler.
     * @returns {*}
     */
    handlers.doHandler = function(handlerName, params) {
      if (handlers.hasOwnProperty(handlerName) && typeof handlers[handlerName] === 'function') {
        return handlers[handlerName](params);
      }
    };

    request().onload = function() {
      let response;

      try {
        response = JSON.parse(this.response);
      } catch (e) {
        response = {message: this.response};
      }

      if (this.status >= STATUS_SUCCESS && this.status < STATUS_ERROR) {
        handlers.doHandler('onSuccess', response);
      } else {
        handlers.doHandler('onError', response);
      }

      handlers.doHandler('always', response);
    };
  }

  /**
   * Send a request to given endpoint.
   *
   * @param {String} endpoint - Endpoint to use.
   * @param {String} [method='GET'] - Request method.
   * @param {Object} [options={}] - Request body or params.
   *
   * @returns {XMLHttpRequest}
   */
  function sendRequest(endpoint, method, options) {
    let url = mageUrl.build(endpoint);
    const query = [],
        request = new XMLHttpRequest();

    method = method || 'GET';
    options = options || {};

    if (method === 'GET') {
      for (const key in options) {
        query.push(key + '=' + encodeURIComponent(options[key]));
      }
    }

    if (query.length) {
      url += '?' + query.join('&');
    }

    request.open(method, url, true);
    request.setRequestHeader('Content-Type', 'application/json');
    request.send(options);

    return request;
  }
});
