<?php

namespace Newtxt\Laravel\Html;

final class FormControlProtectionScript
{
    public static function html(): string
    {
        return <<<'HTML'
<script>
    (function () {
        if (window.__newtxtFormControlProtection) {
            return;
        }

        const protectedSelector = [
            'input',
            'textarea',
            'select',
            'option',
            'optgroup',
            '[role="textbox"]',
            '[role="searchbox"]',
            '[role="combobox"]',
            '[role="listbox"]',
            '[role="option"]',
            '[role="spinbutton"]',
            '[role="checkbox"]',
            '[role="radio"]',
            '[role="switch"]',
            '[data-custom-select="true"]',
            '.custom-select',
            '.custom-select__button',
            '.custom-select__value',
            '.custom-select__menu',
            '.custom-select__group',
            '.custom-select__empty',
            '.custom-select__option',
        ].join(',');

        const scanSelector = `${protectedSelector},[contenteditable]`;

        const shouldProtectElement = (element) => {
            if (!(element instanceof Element)) {
                return false;
            }

            if (element.matches(protectedSelector)) {
                return true;
            }

            const contentEditable = element.getAttribute('contenteditable');

            return contentEditable !== null && contentEditable.toLowerCase() !== 'false';
        };

        const protectElement = (element) => {
            if (!shouldProtectElement(element)) {
                return;
            }

            element.setAttribute('translate', 'no');
            element.setAttribute('data-no-auto-i18n', 'true');
            element.setAttribute('data-cservice-no-translate', 'true');
            element.setAttribute('data-cservice-ignore', 'true');
        };

        const protectTree = (root) => {
            if (root instanceof Element) {
                protectElement(root);
            }

            if (!root || typeof root.querySelectorAll !== 'function') {
                return;
            }

            root.querySelectorAll(scanSelector).forEach(protectElement);
        };

        const start = () => {
            protectTree(document);

            const observerRoot = document.body || document.documentElement;
            const observer = observerRoot && 'MutationObserver' in window
                ? new MutationObserver((mutations) => {
                    mutations.forEach((mutation) => {
                        mutation.addedNodes.forEach(protectTree);
                    });
                })
                : null;

            if (observer && observerRoot) {
                observer.observe(observerRoot, {
                    childList: true,
                    subtree: true,
                });
            }

            window.__newtxtFormControlProtection = {
                disconnect() {
                    observer?.disconnect();
                    delete window.__newtxtFormControlProtection;
                },
                rescan() {
                    protectTree(document);
                },
            };
        };

        if (document.body) {
            start();
        } else if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', start, { once: true });
        } else {
            start();
        }
    })();
</script>
HTML;
    }
}
