<?php

namespace Newtxt\Laravel\Html;

final class VolatileHtmlValues
{
    private const FORM_VALUE_PLACEHOLDER = 'newtxt-volatile-form-value';

    private const META_VALUE_PLACEHOLDER = 'newtxt-volatile-meta-value';

    private const NONCE_PLACEHOLDER = 'newtxt-volatile-nonce';

    /**
     * Remove request-specific security values before hashing or remote rendering.
     */
    public function mask(string $html): string
    {
        $html = $this->replaceAttributeSequence(
            $html,
            null,
            'nonce',
            [self::NONCE_PLACEHOLDER],
        );
        $html = $this->replaceAttributeSequence(
            $html,
            'input',
            'value',
            [self::FORM_VALUE_PLACEHOLDER],
            'name',
            '_token',
        );

        return $this->replaceAttributeSequence(
            $html,
            'meta',
            'content',
            [self::META_VALUE_PLACEHOLDER],
            'name',
            'csrf-token',
        );
    }

    /**
     * Restore current request security values into translated cached HTML.
     */
    public function restore(string $translatedHtml, string $sourceHtml): string
    {
        $translatedHtml = $this->replaceAttributeSequence(
            $translatedHtml,
            null,
            'nonce',
            $this->attributeValues($sourceHtml, null, 'nonce'),
        );
        $translatedHtml = $this->replaceAttributeSequence(
            $translatedHtml,
            'input',
            'value',
            $this->attributeValues($sourceHtml, 'input', 'value', 'name', '_token'),
            'name',
            '_token',
        );

        return $this->replaceAttributeSequence(
            $translatedHtml,
            'meta',
            'content',
            $this->attributeValues($sourceHtml, 'meta', 'content', 'name', 'csrf-token'),
            'name',
            'csrf-token',
        );
    }

    /**
     * @return list<string>
     */
    private function attributeValues(
        string $html,
        ?string $tagName,
        string $attribute,
        ?string $filterAttribute = null,
        ?string $filterValue = null,
    ): array {
        preg_match_all($this->tagPattern($tagName), $html, $matches);
        $values = [];

        foreach ($matches[0] ?? [] as $tag) {
            if (!$this->matchesFilter($tag, $filterAttribute, $filterValue)) {
                continue;
            }

            $value = $this->attributeValue($tag, $attribute);
            if ($value !== null) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * @param list<string> $values
     */
    private function replaceAttributeSequence(
        string $html,
        ?string $tagName,
        string $attribute,
        array $values,
        ?string $filterAttribute = null,
        ?string $filterValue = null,
    ): string {
        if ($values === []) {
            return $html;
        }

        $index = 0;

        return preg_replace_callback(
            $this->tagPattern($tagName),
            function (array $matches) use (
                $attribute,
                $values,
                $filterAttribute,
                $filterValue,
                &$index,
            ): string {
                $tag = $matches[0];
                if (!$this->matchesFilter($tag, $filterAttribute, $filterValue)
                    || $this->attributeValue($tag, $attribute) === null) {
                    return $tag;
                }

                $value = $values[$index] ?? $values[0];
                $index++;

                return $this->replaceAttribute($tag, $attribute, $value);
            },
            $html,
        ) ?? $html;
    }

    private function matchesFilter(string $tag, ?string $attribute, ?string $value): bool
    {
        if ($attribute === null || $value === null) {
            return true;
        }

        $candidate = $this->attributeValue($tag, $attribute);

        return $candidate !== null
            && strcasecmp(html_entity_decode($candidate, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $value) === 0;
    }

    private function attributeValue(string $tag, string $attribute): ?string
    {
        $attribute = preg_quote($attribute, '/');
        if (preg_match('/(?:^|\s)'.$attribute.'\s*=\s*(["\'])(.*?)\1/isu', $tag, $matches) !== 1) {
            return null;
        }

        return $matches[2];
    }

    private function replaceAttribute(string $tag, string $attribute, string $value): string
    {
        $attribute = preg_quote($attribute, '/');

        return preg_replace_callback(
            '/((?:^|\s)'.$attribute.'\s*=\s*)(["\'])(.*?)\2/isu',
            static fn (array $matches): string => $matches[1].$matches[2].$value.$matches[2],
            $tag,
            1,
        ) ?? $tag;
    }

    private function tagPattern(?string $tagName): string
    {
        if ($tagName === null) {
            return '/<[a-z][a-z0-9:-]*(?:\s[^<>]*?)?>/iu';
        }

        return '/<'.preg_quote($tagName, '/').'\b[^<>]*>/iu';
    }
}
