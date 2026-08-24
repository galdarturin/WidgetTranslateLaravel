<?php

namespace Newtxt\Laravel\Html;

final class FormControlProtectionScript
{
    private const AllowedScriptAttributes = [
        'type',
        'nonce',
        'data-consent-script',
        'data-functional-provider',
    ];

    /**
     * Render the protection script with the same execution policy as the widget loader.
     */
    public static function html(array $attributes = []): string
    {
        $attributes = self::scriptAttributes($attributes);

        $script = <<<'HTML'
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

        return preg_replace('/\A<script>/', '<script' . $attributes . '>', $script, 1) ?? $script;
    }

    /**
     * Keep CSP and consent attributes while rejecting arbitrary script markup.
     */
    private static function scriptAttributes(array $attributes): string
    {
        $rendered = [];

        foreach (self::AllowedScriptAttributes as $name) {
            $value = $attributes[$name] ?? null;
            if ($value === null || $value === false || $value === '') {
                continue;
            }

            if ($value === true) {
                $rendered[] = $name;

                continue;
            }

            $rendered[] = $name . '="' . htmlspecialchars(
                (string) $value,
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8',
            ) . '"';
        }

        return $rendered === [] ? '' : ' ' . implode(' ', $rendered);
    }
}
