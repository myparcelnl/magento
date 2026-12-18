define(['jquery', 'mage/loader'], function ($) {
    'use strict';

    /**
     * Bound via data-mage-init on the settings_button.phtml root div. config keys: ajaxUrl, buttonId,
     * apiKeyFieldId, scopeName, scopeId, successLabel, changedLabel, reloadLabel, failurePrefix,
     * failureLabel, unsavedLabel.
     *
     * The button is disabled while the api key field is disabled (the scope inherits the key) and while
     * the request runs. fetch() does not pass through loaderAjax, so the overlay is started by hand.
     */
    return function (config, element) {
        const button = document.getElementById(config.buttonId);
        const input  = document.getElementById(config.apiKeyFieldId);
        const notice = element.querySelector('[data-role="import-notice"]');
        // The import reads the saved key, so a key typed since the page loaded is not the one it uses.
        const savedKey = input ? input.value : '';

        if (!button) {
            return;
        }

        function report(className, message) {
            notice.className = 'message ' + className;
            notice.textContent = message;
            notice.hidden = false;
        }

        function reloadLink() {
            const link = document.createElement('a');

            link.href = '#';
            link.textContent = config.reloadLabel;
            link.addEventListener('click', function (event) {
                event.preventDefault();
                window.location.reload();
            });

            return link;
        }

        function messageFrom(answer, fallback) {
            return (answer && answer.message) ? config.failurePrefix + ' ' + answer.message : fallback;
        }

        // The api key field is disabled at a scope that inherits its value, and importing against an
        // inherited key from that scope would write the parent's settings.
        if (input && input.disabled) {
            button.setAttribute('disabled', 'disabled');
        } else {
            button.removeAttribute('disabled');
        }

        button.addEventListener('click', function () {
            if (input && input.value !== savedKey) {
                report('message-warning', config.unsavedLabel);

                return;
            }

            notice.hidden = true;
            button.setAttribute('disabled', 'disabled');
            $('body').trigger('processStart');

            fetch(config.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: new URLSearchParams({
                    scope: config.scopeName,
                    scopeId: config.scopeId,
                    form_key: window.FORM_KEY
                }).toString()
            }).then(function (response) {
                return response.json().then(function (answer) {
                    if (!response.ok || !answer || answer.success !== true) {
                        report('message-error', messageFrom(answer, config.failureLabel));

                        return;
                    }

                    if (!answer.changed) {
                        report('message-success', config.successLabel);

                        return;
                    }

                    // The carrier sections come from the imported contract, so only a reload shows them.
                    // The admin reloads: a reload at once would lose the unsaved changes in the form.
                    report('message-success', config.changedLabel);
                    notice.append(' ', reloadLink());
                });
            }).catch(function () {
                // A non-JSON body or a dropped connection: the log is the only place left to look.
                report('message-error', config.failureLabel);
            }).finally(function () {
                $('body').trigger('processStop');
                button.removeAttribute('disabled');
            });
        });
    };
});
