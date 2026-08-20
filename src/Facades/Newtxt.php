<?php

namespace Newtxt\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use Newtxt\Laravel\NewtxtManager;

/**
 * @method static string widgetSnippet(array $attributes = [])
 * @method static array|null renderPage(string $languageCode, string $path, array $options = [])
 * @method static array|null rememberRenderedPage(string $languageCode, string $path, array $options = [])
 * @method static void queueRenderedPageRefresh(string $languageCode, string $path, array $options = [], array $rendered = [])
 * @method static void clearRenderedPageCache(?string $languageCode = null, ?string $path = null)
 * @method static int syncHashedTranslations(string $languageCode, string $path, array $options = [])
 * @method static array putHashedTranslation(string $languageCode, string $sourceText, string $translatedText, array $metadata = [])
 * @method static array|null hashedTranslation(string $languageCode, string $sourceText)
 * @method static array|null recordSourcePage(string $path, string $html, array $options = [])
 * @method static string applySourcePageSeo(string $path, string $html, array $options = [])
 * @method static string applyIncompleteTranslatedPageSeo(string $languageCode, string $path, string $html, array $options = [])
 * @method static array sitemapEntries(array $sourceEntries, ?string $siteUrl = null, array $options = [])
 * @method static array renderedPageSitemapEntries(?string $siteUrl = null, array $options = [])
 * @method static array refreshSitemap(?string $siteUrl = null, array $options = [])
 * @method static array accountSettings(bool $forceRefresh = false)
 * @method static array targetLanguages()
 * @method static bool isRenderedPageReady(array $rendered, ?string $languageCode = null)
 * @method static bool contentRefreshDisabledForPath(string $path)
 * @method static bool capturesImagesForTranslation()
 * @method static bool imageReplacementEnabled()
 * @method static string localizedRedirectPath(string $path, string $languageCode, string $urlMode = 'path')
 * @method static ?string localizedUrl(string $path, string $languageCode, ?string $siteUrl = null, ?string $urlMode = null)
 */
class Newtxt extends Facade
{
    /**
     * Return the service container binding used by the facade.
     */
    protected static function getFacadeAccessor(): string
    {
        return NewtxtManager::class;
    }
}
