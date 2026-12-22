/**
 * The shipment options modal: loads the server-rendered form for orders or shipments, and posts
 * only the fields the merchant changed, so every other field keeps inheriting.
 *
 * The form marks what it needs with data-mypa-* attributes; data-initial holds the value it
 * rendered with, which is what "changed" is measured against.
 */
define(
    [
        'jquery',
        'Magento_Ui/js/modal/modal',
        'mage/translate'
    ],
    function ($, modal) {
        'use strict';

        /** An admin POST with the form key; resolves with the decoded JSON answer. */
        function post(url, params) {
            var body = new URLSearchParams(params || {});

            // Admin POSTs are rejected without it.
            body.set('form_key', window.FORM_KEY);

            return fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: body.toString()
            }).then(function (response) {
                return response.json();
            });
        }

        function idParams(ids, idType) {
            var params = {};

            params[('shipment' === idType ? 'shipment_ids' : 'order_ids')] = ids.join(',');

            return params;
        }

        function isBulk($root) {
            return '1' === String($root.data('bulk'));
        }

        function selectedCarrier($root) {
            return $root.find('[data-mypa-carrier]:checked').val() || '';
        }

        function carrierBlock($root, carrier) {
            return $root.find('[data-mypa-carrier-block]').filter(function () {
                return $(this).attr('data-mypa-carrier-block') === carrier;
            });
        }

        function selectedPackageType($root) {
            return carrierBlock($root, selectedCarrier($root)).find('[data-mypa-package-type]:checked').val() || '';
        }

        function packageBlock($root) {
            var key = selectedCarrier($root) + '|' + selectedPackageType($root);

            return $root.find('[data-mypa-package-block]').filter(function () {
                return $(this).attr('data-mypa-package-block') === key;
            });
        }

        /**
         * Offers 1 up to the label maximum of the selected package type, keeping the amount where it fits.
         * On open a stored amount above the maximum stays as one extra option, unless toggle() had to pick
         * another carrier or package type than the stored one.
         */
        function limitLabelAmount($root, opening) {
            var $type = carrierBlock($root, selectedCarrier($root)).find('[data-mypa-package-type]:checked');
            var max = Number($type.attr('data-mypa-label-max'));
            var $select = $root.find('[data-mypa-field="label_amount"]');
            var amount = Number($select.val()) || 1;
            var stored = Number($select.attr('data-initial')) || 0;
            var kept = opening
                && stored > max
                && selectedCarrier($root) === String($root.attr('data-carrier'))
                && selectedPackageType($root) === String($root.attr('data-package-type'));
            var option;

            if (!max) {
                return;
            }

            $select.empty();

            for (option = 1; option <= max; option++) {
                $select.append($('<option>').val(String(option)).text(String(option)));
            }

            if (kept) {
                $select.append($('<option>').val(String(stored)).text(String(stored)));
            }

            $select.val(String(kept ? stored : Math.min(amount, max)));
        }

        /** Shows the selected carrier and package type, picking the first of each when none is. */
        function toggle($root, opening) {
            var $carriers = $root.find('[data-mypa-carrier]');
            var $types;

            if (!$carriers.filter(':checked').length) {
                $carriers.first().prop('checked', true);
            }

            $root.find('[data-mypa-carrier-block], [data-mypa-package-block]').hide();
            carrierBlock($root, selectedCarrier($root)).show();

            $types = carrierBlock($root, selectedCarrier($root)).find('[data-mypa-package-type]');

            if (!$types.filter(':checked').length) {
                $types.first().prop('checked', true);
            }

            packageBlock($root).show();
            limitLabelAmount($root, opening);

            $root.find('[data-mypa-pickup-warning]').toggle(
                '1' === String($root.data('pickup')) && selectedCarrier($root) !== String($root.data('carrier'))
            );
        }

        function differs($input) {
            var value = $input.is(':checkbox') ? ($input.prop('checked') ? '1' : '0') : String($input.val());

            return value !== String($input.attr('data-initial')) ? value : null;
        }

        /**
         * The changed fields as request parameters under changes[...]. In bulk an empty value is
         * Keep; on one order a value is changed when it differs from what the form rendered.
         */
        function changes($root) {
            var params = {};
            var carrier;
            var packageType;
            var $scope;

            function add($inputs, prefix) {
                $inputs.each(function () {
                    var $input = $(this);
                    var name = $input.attr('data-mypa-field') || $input.attr('data-mypa-option');
                    var value = differs($input);

                    // A field cleared on one order says so with data-mypa-empty; in bulk empty is Keep.
                    if ('' === value) {
                        value = $input.attr('data-mypa-empty') || '';
                    }

                    if (null !== value && '' !== value) {
                        params['changes' + prefix + '[' + name + ']'] = value;
                    }
                });
            }

            if (isBulk($root)) {
                add($root.find('[data-mypa-field]'), '');
                add($root.find('[data-mypa-option]'), '[options]');

                if ('remove' === $root.find('[data-mypa-bulk-date]').val()) {
                    params['changes[delivery_date]'] = 'none';
                } else if ('set' === $root.find('[data-mypa-bulk-date]').val() && $root.find('[data-mypa-bulk-date-value]').val()) {
                    params['changes[delivery_date]'] = $root.find('[data-mypa-bulk-date-value]').val();
                }

                return params;
            }

            carrier = selectedCarrier($root);
            packageType = selectedPackageType($root);
            $scope = packageBlock($root);

            if (carrier && carrier !== String($root.data('carrier'))) {
                params['changes[carrier]'] = carrier;
            }

            if (packageType && (params['changes[carrier]'] || packageType !== String($root.data('package-type')))) {
                params['changes[package_type]'] = packageType;
            }

            add($scope.find('[data-mypa-field]'), '');
            add($scope.find('[data-mypa-option]').not(':disabled'), '[options]');
            add($root.find('[data-mypa-order-field]'), '');

            return params;
        }

        /**
         * @param {Object}   config
         * @param {String}   config.formUrl
         * @param {String}   config.saveUrl
         * @param {String[]} config.ids
         * @param {String}   config.idType    - 'order' or 'shipment'
         * @param {String}   config.title
         * @param {String}   [config.extraHtml] - shown below the options, for the export settings
         * @param {Array}    config.buttons   - {text, class, click(api)}; the buttons stay disabled
         *                                     until the promise click returns settles
         * @param {Function} [config.onOpened] - called with the api once the form is in place
         *
         * @return {Object} the api the buttons receive
         */
        function open(config) {
            var $content = $('<div class="mypa-options-modal"></div>');
            var $messages = $('<div class="mypa-options-modal-messages"></div>');
            var $loading = $('<div class="mypa-options-loading"></div>').text($.mage.__('Loading...'));
            var $form = $('<div class="mypa-options-modal-form"></div>');
            // Hidden with the buttons until the form is in, so nothing below it jumps when it arrives.
            var $extra = $('<div class="mypa-options-modal-extra"></div>').append(config.extraHtml || '').hide();
            var $root = $();
            var $footer;
            var closed = false;
            var api;

            $content.append($loading, $messages, $form, $extra);

            api = {
                $content: $content,

                error: function (message) {
                    $messages.empty().append(
                        $('<div class="message message-error error"></div>').append($('<div></div>').text(message))
                    );
                },

                changes: function () {
                    return $root.length ? changes($root) : {};
                },

                hasChanges: function () {
                    return 0 < Object.keys(api.changes()).length;
                },

                /** Resolves with the answer once saved, or with {} when nothing changed. Rejects after showing why. */
                save: function () {
                    if (!api.hasChanges()) {
                        return Promise.resolve({});
                    }

                    $('body').trigger('processStart');

                    return post(config.saveUrl, $.extend(idParams(config.ids, config.idType), api.changes()))
                        .catch(function () {
                            return {error: $.mage.__('The MyParcel options could not be saved.')};
                        })
                        .then(function (answer) {
                            if (answer.error) {
                                api.error(answer.error);

                                throw new Error(answer.error);
                            }

                            return answer;
                        })
                        .finally(function () {
                            $('body').trigger('processStop');
                        });
                },

                close: function () {
                    closed = true;
                    $content.modal('closeModal');
                }
            };

            modal({
                type: 'popup',
                title: config.title,
                buttons: config.buttons.map(function (button) {
                    return {
                        text: button.text,
                        class: button.class || '',
                        click: function () {
                            var $buttons = $footer.find('button');

                            function enable() {
                                // A closing modal stays clickable while it fades out.
                                if (!closed) {
                                    $buttons.prop('disabled', false);
                                }
                            }

                            // Disabled, not only covered by the spinner: Enter on a focused button
                            // gets past it, and a second click can export the orders twice.
                            if ($buttons.prop('disabled')) {
                                return;
                            }

                            $buttons.prop('disabled', true);
                            Promise.resolve(button.click(api)).then(enable, enable);
                        }
                    };
                }),
                closed: function () {
                    $content.remove();
                }
            }, $content);

            $content.modal('openModal');

            $footer = $content.closest('.modal-inner-wrap').find('.modal-footer').hide();

            post(config.formUrl, idParams(config.ids, config.idType))
                .catch(function () {
                    return {error: $.mage.__('The MyParcel options could not be loaded.')};
                })
                .then(function (answer) {
                    $loading.remove();

                    if (answer.error) {
                        // Nothing to save or export: the close button in the header stays.
                        api.error(answer.error);

                        return;
                    }

                    $form.html(answer.html);
                    $extra.show();
                    $footer.show();
                    $root = $form.find('[data-mypa-options]');
                    $root.on('change', '[data-mypa-carrier], [data-mypa-package-type]', function () {
                        toggle($root);
                    });
                    $root.on('change', '[data-mypa-no-date]', function () {
                        var $date = $root.find('[data-mypa-field="delivery_date"]');

                        $date.prop('disabled', this.checked).val(this.checked ? '' : $date.attr('data-initial'));
                    });
                    $root.on('change', '[data-mypa-bulk-date]', function () {
                        $root.find('[data-mypa-bulk-date-value]').toggle('set' === $(this).val());
                    });

                    if (!isBulk($root)) {
                        toggle($root, true);
                    }

                    if (config.onOpened) {
                        config.onOpened(api);
                    }
                });

            return api;
        }

        return {open: open, post: post};
    }
);
