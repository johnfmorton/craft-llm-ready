<?php

declare(strict_types=1);

namespace johnfmorton\llmready;

use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\base\Plugin;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\errors\SiteNotFoundException;
use craft\events\ConfigEvent;
use craft\events\DeleteSiteEvent;
use craft\events\ElementEvent;
use craft\events\EntryTypeEvent;
use craft\events\ModelEvent;
use craft\events\PluginEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\SectionEvent;
use craft\events\TemplateEvent;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\models\Site;
use craft\services\Dashboard;
use craft\services\Elements;
use craft\services\Entries;
use craft\services\Plugins;
use craft\services\Sites;
use craft\services\UserPermissions;
use craft\services\Utilities;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use johnfmorton\llmready\http\MarkdownMiddleware;
use johnfmorton\llmready\models\Settings;
use johnfmorton\llmready\records\SectionSettingRecord;
use johnfmorton\llmready\services\AnalyticsService;
use johnfmorton\llmready\services\CacheDetectionService;
use johnfmorton\llmready\services\DetectionService;
use johnfmorton\llmready\services\IndexCacheService;
use johnfmorton\llmready\services\LlmsTxtService;
use johnfmorton\llmready\services\MarkdownService;
use johnfmorton\llmready\services\SeoService;
use johnfmorton\llmready\utilities\CacheCheckUtility;
use johnfmorton\llmready\variables\LlmReadyVariable;
use johnfmorton\llmready\web\assets\webmcp\WebMcpAsset;
use johnfmorton\llmready\widgets\AnalyticsWidget;
use yii\base\ActionEvent;
use yii\base\Event;

/**
 * LLM Ready plugin
 *
 * Serves Markdown versions of Craft CMS pages to AI crawlers and LLMs.
 *
 * @method static LlmReady getInstance()
 * @method Settings getSettings()
 * @property-read MarkdownService $markdownService
 * @property-read LlmsTxtService $llmsTxtService
 * @property-read IndexCacheService $indexCacheService
 * @property-read DetectionService $detectionService
 * @property-read CacheDetectionService $cacheDetectionService
 * @property-read AnalyticsService $analyticsService
 * @property-read SeoService $seoService
 */
class LlmReady extends Plugin
{
    public const PROJECT_CONFIG_PATH = 'llm-ready.sectionSettings';

    public const PERMISSION_VIEW_ANALYTICS = 'llm-ready:viewAnalytics';
    public const PERMISSION_PURGE_ANALYTICS = 'llm-ready:purgeAnalytics';

    public string $schemaVersion = '1.6.0';
    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;

    /**
     * Memoized result of resolving the current request's path to an Entry.
     * `null` = not resolved yet; `false` = resolved, no entry. Shared by the
     * discovery-tag and WebMCP injection handlers so a page render performs
     * the URI lookup once.
     */
    private Entry|false|null $resolvedPageEntry = null;

    /**
     * @var string|null The discovery `Link` header for the page being rendered,
     * which MarkdownMiddleware adds to the response on Craft 6.
     */
    public ?string $pendingLinkHeader = null;

    public static function config(): array
    {
        return [
            'components' => [
                'markdownService' => MarkdownService::class,
                'llmsTxtService' => LlmsTxtService::class,
                'indexCacheService' => IndexCacheService::class,
                'detectionService' => DetectionService::class,
                'cacheDetectionService' => CacheDetectionService::class,
                'analyticsService' => AnalyticsService::class,
                'seoService' => SeoService::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        // Only register front-end handlers for site requests
        if (Craft::$app->getRequest()->getIsSiteRequest()) {
            $this->registerUrlRules();
            $this->registerContentNegotiationHandler();
            $this->registerDiscoveryTagInjection();
            $this->registerWebMcpInjection();
            $this->registerTemplateVariable();
        }

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $this->registerCpUrlRules();
        }

        $this->registerUserPermissions();
        $this->registerDashboardWidget();
        $this->registerUtilities();
        $this->registerCacheInvalidation();
        $this->registerProjectConfigListeners();
        $this->registerSiteListeners();
    }

    public function getCpNavItem(): ?array
    {
        if (!$this->getSettings()->enableAnalytics) {
            return null;
        }

        if (!Craft::$app->getUser()->checkPermission(self::PERMISSION_VIEW_ANALYTICS)) {
            return null;
        }

        return parent::getCpNavItem();
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        // Settings present in config/llm-ready.php override the control
        // panel; the template flags each such field and disables it.
        $configOverrides = Craft::$app->getConfig()->getConfigFromFile('llm-ready');

        // Get all sections with their site settings for the template
        $sections = Craft::$app->getEntries()->getAllSections();
        $sites = Craft::$app->getSites()->getAllSites();
        $projectConfig = Craft::$app->getProjectConfig();

        $sectionData = [];
        foreach ($sections as $section) {
            $siteSettings = $section->getSiteSettings();

            // Skip homepage Singles — they can't serve .md URLs
            $isHomepage = false;
            foreach ($siteSettings as $siteSetting) {
                if ($siteSetting->uriFormat === '__home__') {
                    $isHomepage = true;
                    break;
                }
            }
            if ($isHomepage) {
                continue;
            }
            $sectionSites = [];

            foreach ($sites as $site) {
                if (!isset($siteSettings[$site->id])) {
                    continue;
                }

                $siteSetting = $siteSettings[$site->id];
                if (!$siteSetting->hasUrls) {
                    continue;
                }

                // Read from project config using UIDs
                $configPath = self::PROJECT_CONFIG_PATH . ".{$section->uid}.{$site->uid}";
                $config = $projectConfig->get($configPath);

                $sectionSites[] = [
                    'site' => $site,
                    'enabled' => $config['enabled'] ?? true,
                    'llmTemplate' => $config['llmTemplate'] ?? '',
                    'label' => $config['label'] ?? '',
                ];
            }

            if (!empty($sectionSites)) {
                $sectionData[] = [
                    'section' => $section,
                    // Craft 6's section type is a backed enum, not a string
                    // (Craft 5's types only know the string, hence the ignore).
                    // @phpstan-ignore instanceof.alwaysFalse
                    'type' => $section->type instanceof \BackedEnum ? (string)$section->type->value : (string)$section->type,
                    'sites' => $sectionSites,
                ];
            }
        }

        return Craft::$app->getView()->renderTemplate('llm-ready/settings/index', [
            'settings' => $this->getSettings(),
            'sectionData' => $sectionData,
            'cacheCheck' => $this->cacheDetectionService->getCheckData(),
            // Sites whose base URL comes from the request's Host header: their
            // Markdown and index files are built on every request, uncached.
            'hostDerivedSites' => array_values(array_map(
                fn($site) => $site->getName(),
                array_filter(
                    Craft::$app->getSites()->getAllSites(),
                    fn($site) => !$this->markdownService->hasFixedBaseUrl($site),
                ),
            )),
            'configOverrides' => $configOverrides,
            // Craft 6 keeps config files in config/craft/.
            'configFile' => self::isCraft6() ? 'config/craft/llm-ready.php' : 'config/llm-ready.php',
        ]);
    }

    /**
     * @inheritdoc
     */
    public function afterSaveSettings(): void
    {
        parent::afterSaveSettings();

        // Save per-section settings to project config
        $request = Craft::$app->getRequest();
        $allSettings = $request->getBodyParam('settings');
        $sectionSettings = $allSettings['sectionSettings'] ?? null;

        if (is_array($sectionSettings)) {
            $projectConfig = Craft::$app->getProjectConfig();
            $sectionsService = Craft::$app->getEntries();
            $sitesService = Craft::$app->getSites();

            foreach ($sectionSettings as $sectionId => $sites) {
                $section = $sectionsService->getSectionById((int) $sectionId);
                if ($section === null) {
                    continue;
                }

                foreach ($sites as $siteId => $values) {
                    $site = $sitesService->getSiteById((int) $siteId);
                    if ($site === null) {
                        continue;
                    }

                    // Capped to match the DB column that mirrors it.
                    $label = mb_substr(trim((string) ($values['label'] ?? '')), 0, 255);

                    $config = [
                        'enabled' => !empty($values['enabled']),
                        'llmTemplate' => !empty($values['llmTemplate']) ? $values['llmTemplate'] : null,
                    ];

                    // Written only when set, so upgrading doesn't add a
                    // `label: null` line to every section's project config.
                    if ($label !== '') {
                        $config['label'] = $label;
                    }

                    $configPath = self::PROJECT_CONFIG_PATH . ".{$section->uid}.{$site->uid}";
                    $projectConfig->set($configPath, $config);
                }
            }
        }

        // Clear the data cache so template/setting changes take effect immediately.
        Craft::$app->getCache()->flush();

        // That flush took the served /llms.txt with it. Rebuild it in the
        // background so the next visitor isn't the one waiting on it (#46).
        $this->indexCacheService->queueRegeneration();
    }

    /**
     * Register URL rules for .md suffix and /llms.txt
     */
    private function registerUrlRules(): void
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            function(RegisterUrlRulesEvent $event) {
                // Leaving the rules unregistered is what makes a disabled
                // llms.txt 404 — there is no route for Craft to match.
                if ($this->getSettings()->enableLlmsTxt) {
                    // Route for /llms.txt
                    $event->rules['llms.txt'] = 'llm-ready/markdown/llms-txt';

                    // Redirect /.well-known/llms.txt → /llms.txt (RFC 8615)
                    $event->rules['.well-known/llms.txt'] = 'llm-ready/markdown/well-known-llms-txt';
                }

                // Catch-all route for *.md URLs using Yii2 UrlRule with suffix
                // Use .+ (not .*) to avoid matching the bare homepage
                $event->rules[] = [
                    'pattern' => '<path:.+>',
                    'route' => 'llm-ready/markdown/serve',
                    'suffix' => '.md',
                ];
            },
        );
    }

    /**
     * Register custom user permissions for the analytics dashboard
     */
    private function registerUserPermissions(): void
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function(RegisterUserPermissionsEvent $event) {
                $event->permissions[] = [
                    'heading' => 'LLM Ready',
                    'permissions' => [
                        self::PERMISSION_VIEW_ANALYTICS => [
                            'label' => 'View the analytics dashboard',
                            'nested' => [
                                self::PERMISSION_PURGE_ANALYTICS => [
                                    'label' => 'Purge analytics data',
                                ],
                            ],
                        ],
                    ],
                ];
            },
        );
    }

    /**
     * Register the dashboard widget so admins can drop it on their CP Dashboard
     */
    private function registerDashboardWidget(): void
    {
        Event::on(
            Dashboard::class,
            Dashboard::EVENT_REGISTER_WIDGET_TYPES,
            function(RegisterComponentTypesEvent $event) {
                $event->types[] = AnalyticsWidget::class;
            },
        );
    }

    /**
     * Register the cache check utility.
     *
     * The utility matters most in production, where `allowAdminChanges` is
     * typically off and the Settings section (with the same summary) is
     * hidden entirely — opening the utility there is what records that
     * environment's result for other environments to see.
     */
    private function registerUtilities(): void
    {
        Event::on(
            Utilities::class,
            Utilities::EVENT_REGISTER_UTILITIES,
            function(RegisterComponentTypesEvent $event) {
                $event->types[] = CacheCheckUtility::class;
            },
        );
    }

    /**
     * Register CP URL rules for the analytics dashboard
     */
    private function registerCpUrlRules(): void
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function(RegisterUrlRulesEvent $event) {
                $event->rules['llm-ready'] = 'llm-ready/analytics/index';
                $event->rules['llm-ready/data'] = 'llm-ready/analytics/data';
            },
        );
    }

    /**
     * Register handler for content negotiation and user-agent detection
     */
    private function registerContentNegotiationHandler(): void
    {
        if (self::isCraft6()) {
            // Craft 6 serves entry pages from Laravel routes, which never fire
            // Yii's EVENT_BEFORE_ACTION. The middleware makes the same decision
            // through negotiatedMarkdown().
            MarkdownMiddleware::register();
            return;
        }

        Event::on(
            \yii\web\Application::class,
            \yii\web\Application::EVENT_BEFORE_ACTION,
            function(ActionEvent $event) {
                // Craft renders its error page through an action too. When
                // the entry's template answered with a 403 or 404, rendering
                // it again for the error page would throw inside the error
                // handler, so leave the error page alone.
                if ($event->action->getUniqueId() === Craft::$app->getErrorHandler()->errorAction) {
                    return;
                }

                $markdown = $this->negotiatedMarkdown();
                if ($markdown === null) {
                    return;
                }

                $response = Craft::$app->getResponse();
                $response->format = \yii\web\Response::FORMAT_RAW;
                foreach ($markdown['headers'] as $name => $value) {
                    $response->getHeaders()->set($name, $value);
                }
                $response->data = $markdown['content'];
                $response->send();
                Craft::$app->end();
            },
        );
    }

    /**
     * The Markdown to serve on an entry's canonical URL for the current
     * request, when content negotiation (`Accept: text/markdown`) or
     * user-agent detection asks for it, or null to serve the normal page.
     *
     * Shared by the Craft 5 path (a Yii EVENT_BEFORE_ACTION handler) and the
     * Craft 6 path (MarkdownMiddleware). Logs the analytics request and opts
     * out of in-Craft page caching when it returns Markdown.
     *
     * @return array{content: string, headers: array<string, string>}|null
     */
    public function negotiatedMarkdown(): ?array
    {
        $settings = $this->getSettings();
        if (!$settings->enabled) {
            return null;
        }

        $request = Craft::$app->getRequest();

        // Skip if this is already a .md request (handled by URL rules)
        if ($this->detectionService->isMarkdownUrlRequest($request->getPathInfo())) {
            return null;
        }

        // Skip if not a front-end GET request
        if (!$request->getIsSiteRequest() || !$request->getIsGet()) {
            return null;
        }

        // While the system is offline, leave the request to Craft, which
        // serves its offline response to anyone it wouldn't let see the site.
        if (!$this->canAccessSite()) {
            return null;
        }

        // Check content negotiation and user-agent detection
        if (!$this->detectionService->shouldServeMarkdown($request)) {
            return null;
        }

        $path = $request->getPathInfo();
        $site = Craft::$app->getSites()->getCurrentSite();

        // Resolve the element for this path
        $element = Craft::$app->getElements()->getElementByUri(
            $path ?: '__home__',
            $site->id,
        );

        if (!$element instanceof Entry) {
            return null;
        }

        // A disabled section, a non-live entry, or a noindex or excluded one
        // falls through to the normal HTML response rather than being
        // negotiated into Markdown.
        if (!$this->markdownService->canServeEntry($element, $site)) {
            return null;
        }

        $content = $this->markdownService->renderMarkdown($element, $site);

        $headers = [
            'Content-Type' => 'text/markdown; charset=utf-8',
            // Markdown on the canonical URL varies by UA/Accept;
            // keep it out of shared caches to avoid poisoning (#24).
            'Cache-Control' => 'private, no-store',
            'Vary' => 'User-Agent, Accept',
        ];

        if ($settings->noindexHeader) {
            $headers['X-Robots-Tag'] = 'noindex';
        }

        $headers['Link'] = "<{$element->getUrl()}>; rel=\"canonical\"";

        // Cache headers don't reach a page cache running
        // inside Craft itself, so ask it directly.
        $this->preventPageCaching();

        if ($settings->enableAnalytics) {
            $this->analyticsService->logRequest(
                $site->id,
                $element->getCanonicalId(),
                'negotiated',
                $this->analyticsService->identifyBot($request),
                $element->uri !== null && $element->uri !== '' ? $element->uri : '__home__',
            );
        }

        return ['content' => $content, 'headers' => $headers];
    }

    /**
     * Whether Craft CMS 6 (running this plugin through the yii2 adapter) is installed.
     */
    public static function isCraft6(): bool
    {
        return class_exists('CraftCms\\Cms\\Cms');
    }

    /**
     * Whether the current visitor may see the front end, by the same rules
     * Craft applies to site controllers: the system is live, the request has
     * a valid site token, or the user may access the site while it's offline.
     *
     * On Craft 6 the system is offline while Laravel is in maintenance mode
     * (the adapter's `getIsLive()` is deprecated). Craft's middleware already
     * keeps out visitors it wouldn't let see the site, but this doesn't rely
     * on running after it: while maintenance mode is on, nobody gets Markdown.
     * A user Craft lets in then sees the HTML page instead.
     */
    private function canAccessSite(): bool
    {
        if (self::isCraft6()) {
            // Laravel's app() helper: Craft 5 doesn't have it, hence the call by name.
            return !\call_user_func('app')->isDownForMaintenance();
        }

        if (Craft::$app->getIsLive()) {
            return true;
        }

        $request = Craft::$app->getRequest();
        if ($request instanceof \craft\web\Request && $request->hasValidSiteToken()) {
            return true;
        }

        $user = Craft::$app->getUser();

        return !$user->getIsGuest() && $user->checkPermission('accessSiteWhenSystemIsOff');
    }

    /**
     * Stop an in-Craft page cache from storing the Markdown response that was
     * just built for the canonical URL.
     *
     * `Cache-Control: private, no-store` handles shared caches sitting in
     * front of the site, but a page cache running inside Craft never sees
     * those headers. Blitz decides what to store from the response *format*
     * plus its own URI patterns — `getIsCacheableResponse()` does not look at
     * `Cache-Control` at all. Its default of `cacheNonHtmlResponses = false`
     * happens to spare us, since this response is `FORMAT_RAW` rather than
     * `FORMAT_HTML`, but that is incidental: turning that documented setting
     * on is enough for Blitz to store Markdown under the canonical URI and
     * serve it to every subsequent visitor — under `Content-Type: text/html`,
     * so browsers try to render it as a page.
     *
     * So opt out through Blitz's own API rather than relying on a header it
     * never reads. The `.md` URLs and `/llms.txt` are deliberately left
     * cacheable: each is its own URL with a single representation.
     */
    private function preventPageCaching(): void
    {
        $blitzClass = '\putyourlightson\blitz\Blitz';

        if (!class_exists($blitzClass) || !Craft::$app->getPlugins()->isPluginEnabled('blitz')) {
            return;
        }

        try {
            $blitzClass::$plugin->generateCache->options->cachingEnabled = false;
            // PHPStan resolves nothing through the dynamic class string and so
            // sees no throw above, but Yii's __get() raises
            // UnknownPropertyException for a component that isn't defined —
            // exactly the Blitz API change this guards against.
            // @phpstan-ignore catch.neverThrown
        } catch (\Throwable $e) {
            Craft::warning(
                "LLM Ready: could not opt out of Blitz page caching: {$e->getMessage()}",
                __METHOD__,
            );
        }
    }

    /**
     * Advertise the Markdown alternate to AI crawlers, via the HTML
     * `<link rel="alternate">` tag and/or the HTTP `Link` header (RFC 8288).
     * Both are independently toggleable in plugin settings; default-on.
     */
    private function registerDiscoveryTagInjection(): void
    {
        Event::on(
            View::class,
            View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE,
            function(TemplateEvent $event) {
                $settings = $this->getSettings();
                if (!$settings->enabled) {
                    return;
                }
                if (!$settings->autoInjectDiscoveryTag && !$settings->autoInjectLinkHeader) {
                    return;
                }

                $request = Craft::$app->getRequest();

                // Allow GET and HEAD — per RFC 9110, HEAD must return the same
                // headers as GET, and some clients (monitoring, link-checkers,
                // `curl -I`) only issue HEAD.
                if (!$request->getIsGet() && !$request->getIsHead()) {
                    return;
                }

                // Nothing is served as Markdown to a visitor who can't see
                // the site while it's offline, so there's nothing to advertise.
                if (!$this->canAccessSite()) {
                    return;
                }

                // Find the matched element
                $site = Craft::$app->getSites()->getCurrentSite();
                $element = $this->resolvePageEntry();

                if ($element === null) {
                    return;
                }

                // Advertise a Markdown alternate only where one is served: the
                // same check as the .md route, so a non-live, noindex or
                // excluded entry gets none. This handler also runs while
                // Craft renders its error and offline templates, where the
                // path can belong to an entry that isn't being shown.
                $isPreview = $this->markdownService->isPreviewOf($element);
                if (!$this->markdownService->canServeEntry($element, $site, $isPreview)) {
                    return;
                }

                $url = $element->getUrl();
                if (!$url) {
                    return;
                }

                // The home page's alternate is /llms.txt — there is no `.md`
                // for the bare home page, since the catch-all rule matches
                // `.+`. So with llms.txt off the home page has no Markdown
                // alternate to advertise at all.
                $isHome = $element->uri === '__home__';
                if ($isHome && !$settings->enableLlmsTxt) {
                    return;
                }

                // A preview URL carries its token in the query string, so the
                // suffix goes on the path and the query follows it.
                [$urlPath, $urlQuery] = array_pad(explode('?', $url, 2), 2, null);
                $alternateUrl = ($isHome
                    ? rtrim($urlPath, '/') . '/llms.txt'
                    : rtrim($urlPath, '/') . '.md')
                    . ($urlQuery !== null ? '?' . $urlQuery : '');

                // The `.md` URL only serves a preview with its token. Craft 5
                // keeps the token in a preview's URLs; Craft 6 doesn't.
                if ($isPreview) {
                    $tokenParam = Craft::$app->getConfig()->getGeneral()->tokenParam;
                    $token = $request->getToken();
                    parse_str((string) $urlQuery, $queryParams);
                    if ($token !== null && !isset($queryParams[$tokenParam])) {
                        $alternateUrl .= ($urlQuery !== null ? '&' : '?')
                            . http_build_query([$tokenParam => $token]);
                    }
                }

                if ($settings->autoInjectDiscoveryTag) {
                    Craft::$app->getView()->registerLinkTag([
                        'rel' => 'alternate',
                        'type' => 'text/markdown',
                        'href' => $alternateUrl,
                    ]);
                }

                if ($settings->autoInjectLinkHeader) {
                    // `add` (not `set`) because Link can carry multiple values
                    // — preserves anything else already on the response.
                    $link = "<{$alternateUrl}>; rel=\"alternate\"; type=\"text/markdown\"";
                    if (self::isCraft6()) {
                        // Craft 6 sends a Laravel response, not Yii's;
                        // MarkdownMiddleware adds this to it.
                        $this->pendingLinkHeader = $link;
                    } else {
                        Craft::$app->getResponse()->getHeaders()->add('Link', $link);
                    }
                }
            },
        );
    }

    /**
     * Resolve the current request's path to an Entry, once per request.
     */
    private function resolvePageEntry(): ?Entry
    {
        if ($this->resolvedPageEntry === null) {
            $path = Craft::$app->getRequest()->getPathInfo();
            $site = Craft::$app->getSites()->getCurrentSite();
            $element = Craft::$app->getElements()->getElementByUri($path ?: '__home__', $site->id);

            $this->resolvedPageEntry = $element instanceof Entry ? $element : false;
        }

        return $this->resolvedPageEntry ?: null;
    }

    /**
     * Inject the WebMCP tool bootstrap on site pages.
     *
     * Registers read-only tools for in-browser AI agents: a site-wide
     * `get-site-overview` (backed by /llms.txt) on every rendered page, and
     * `get-page-content` on entry pages. The page tool's visibility rules
     * are deliberately the same as the discovery tag's — it only registers
     * when the entry's `.md` URL would actually serve (enabled section, live
     * entry with a URL, not noindex) — and both tools fetch existing public
     * URLs, so an in-browser agent can never reach content the crawler
     * surface hides.
     */
    private function registerWebMcpInjection(): void
    {
        Event::on(
            View::class,
            View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE,
            function(TemplateEvent $event) {
                $settings = $this->getSettings();
                if (!$settings->autoInjectWebMcp) {
                    return;
                }

                $config = $this->getWebMcpConfig();
                if ($config === null) {
                    return;
                }

                $view = Craft::$app->getView();

                $token = $settings->getWebMcpOriginTrialToken();
                if ($token !== '') {
                    $view->registerMetaTag([
                        'http-equiv' => 'origin-trial',
                        'content' => $token,
                    ], 'llm-ready-webmcp-ot');
                }

                $view->registerAssetBundle(WebMcpAsset::class);

                $view->registerScript(
                    $this->encodeWebMcpConfig($config),
                    View::POS_END,
                    ['type' => 'application/json', 'id' => 'llm-ready-webmcp'],
                    'llm-ready-webmcp',
                );
            },
        );
    }

    /**
     * Expose `craft.llmReady` in site templates.
     */
    private function registerTemplateVariable(): void
    {
        Event::on(
            CraftVariable::class,
            CraftVariable::EVENT_INIT,
            function(Event $event) {
                /** @var CraftVariable $variable */
                $variable = $event->sender;
                $variable->set('llmReady', LlmReadyVariable::class);
            },
        );
    }

    /**
     * Decide which WebMCP tools the current request should offer.
     *
     * Returns the configuration the bootstrap script reads from its JSON
     * data island (`llmsTxtUrl`, `pageMarkdownUrl`), or `null` when nothing
     * should be injected: plugin or WebMCP disabled, a non-GET request, or
     * no tool applying to the page. The page tool's visibility rules are
     * deliberately the same as the discovery tag's — it only registers when
     * the entry's `.md` URL would actually serve (enabled section, live entry
     * with a URL, not noindex) — and both tools fetch existing public URLs,
     * so an in-browser agent can never reach content the crawler surface
     * hides.
     *
     * @param Entry|null $entry The page's entry, when the template knows it
     *   (custom routes). Defaults to resolving the request path.
     * @return array<string, string>|null
     */
    public function getWebMcpConfig(?Entry $entry = null): ?array
    {
        $settings = $this->getSettings();
        if (!$settings->enabled || !$settings->enableWebMcp) {
            return null;
        }

        if (!Craft::$app->getRequest()->getIsGet()) {
            return null;
        }

        // Nothing is served to a visitor who can't see the site while it's
        // offline, so there are no tools to offer.
        if (!$this->canAccessSite()) {
            return null;
        }

        $site = Craft::$app->getSites()->getCurrentSite();
        $config = [];

        // Site overview tool — any rendered page, when llms.txt serves
        if ($settings->enableLlmsTxt) {
            $baseUrl = $site->getBaseUrl();
            if ($baseUrl) {
                $config['llmsTxtUrl'] = rtrim($baseUrl, '/') . '/llms.txt';
            }
        }

        // Page content tool — entry pages whose .md URL would serve. The
        // bare home page has no .md URL (the catch-all rule matches `.+`),
        // so it offers no page tool. The check is the .md route's own
        // (section enabled, live, has a URL, not noindex, not excluded by
        // EVENT_INCLUDE_ENTRY or a controller route), without the preview
        // exception: the tool fetches the public .md URL, which carries no
        // preview token.
        $element = $entry ?? $this->resolvePageEntry();
        if (
            $element !== null
            && $element->uri !== '__home__'
            && $this->markdownService->canServeEntry($element, $site, false)
        ) {
            $url = $element->getUrl();
            if ($url) {
                $config['pageMarkdownUrl'] = rtrim($url, '/') . '.md';
            }
        }

        return $config === [] ? null : $config;
    }

    /**
     * Render the WebMCP bootstrap as literal markup, for templates that
     * place it themselves via `{{ craft.llmReady.webMcp() }}`.
     *
     * Same three pieces the automatic injection registers — origin-trial
     * meta tag (when a token is set), JSON data island, deferred script —
     * but emitted inline so they land wherever the tag sits and on any
     * render path, including templates that never pass through Craft's
     * page pipeline. Empty when {@see getWebMcpConfig()} decides nothing
     * applies.
     */
    public function renderWebMcpHtml(?Entry $entry = null): string
    {
        $config = $this->getWebMcpConfig($entry);
        if ($config === null) {
            return '';
        }

        $settings = $this->getSettings();
        $assetManager = Craft::$app->getAssetManager();
        $bundle = $assetManager->getBundle(WebMcpAsset::class);
        $scriptUrl = $assetManager->getAssetUrl($bundle, 'js/webmcp.js');

        $html = '';

        $token = $settings->getWebMcpOriginTrialToken();
        if ($token !== '') {
            $html .= Html::tag('meta', '', [
                'http-equiv' => 'origin-trial',
                'content' => $token,
            ]) . "\n";
        }

        $html .= Html::script($this->encodeWebMcpConfig($config), [
            'type' => 'application/json',
            'id' => 'llm-ready-webmcp',
        ]) . "\n";

        $html .= Html::jsFile($scriptUrl, ['defer' => true]) . "\n";

        return $html;
    }

    /**
     * JSON-encode the data island. JSON_HEX_TAG keeps a literal `</script>`
     * inside any value from breaking out of it.
     *
     * @param array<string, string> $config
     */
    private function encodeWebMcpConfig(array $config): string
    {
        return Json::encode(
            $config,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG,
        );
    }

    /**
     * Register project config event listeners to sync DB from project config
     */
    private function registerProjectConfigListeners(): void
    {
        $projectConfig = Craft::$app->getProjectConfig();

        // Listen for add/update on individual section+site settings
        $projectConfig->onAdd(self::PROJECT_CONFIG_PATH . '.{uid}.{uid}', [$this, 'handleChangedSectionSetting']);
        $projectConfig->onUpdate(self::PROJECT_CONFIG_PATH . '.{uid}.{uid}', [$this, 'handleChangedSectionSetting']);
        $projectConfig->onRemove(self::PROJECT_CONFIG_PATH . '.{uid}.{uid}', [$this, 'handleRemovedSectionSetting']);
    }

    /**
     * Register site event listeners to keep project config in sync
     */
    private function registerSiteListeners(): void
    {
        Event::on(
            Sites::class,
            Sites::EVENT_AFTER_DELETE_SITE,
            [$this, 'handleDeletedSite'],
        );
    }

    /**
     * Returns a site by its UID, or null if no such site exists.
     *
     * Sites::getSiteByUid() throws for an unknown UID rather than returning null.
     */
    public static function siteByUidOrNull(string $uid): ?Site
    {
        try {
            return Craft::$app->getSites()->getSiteByUid($uid);
        } catch (SiteNotFoundException) {
            return null;
        }
    }

    /**
     * Handle a section setting being added or updated in project config
     */
    public function handleChangedSectionSetting(ConfigEvent $event): void
    {
        // Path is llm-ready.sectionSettings.{sectionUid}.{siteUid}
        $sectionUid = $event->tokenMatches[0];
        $siteUid = $event->tokenMatches[1];

        $section = Craft::$app->getEntries()->getSectionByUid($sectionUid);
        $site = self::siteByUidOrNull($siteUid);

        if ($section === null || $site === null) {
            return;
        }

        /** @var SectionSettingRecord|null $record */
        $record = SectionSettingRecord::find()
            ->where([
                'sectionId' => $section->id,
                'siteId' => $site->id,
            ])
            ->one();

        if ($record === null) {
            $record = new SectionSettingRecord();
            $record->sectionId = $section->id;
            $record->siteId = $site->id;
        }

        $record->enabled = $event->newValue['enabled'] ?? true;
        $record->llmTemplate = $event->newValue['llmTemplate'] ?? null;
        $record->label = $event->newValue['label'] ?? null;
        $record->save();

        $this->invalidateSectionOutput($section->id);
    }

    /**
     * Handle a section setting being removed from project config
     */
    public function handleRemovedSectionSetting(ConfigEvent $event): void
    {
        $sectionUid = $event->tokenMatches[0];
        $siteUid = $event->tokenMatches[1];

        $section = Craft::$app->getEntries()->getSectionByUid($sectionUid);
        $site = self::siteByUidOrNull($siteUid);

        if ($section === null || $site === null) {
            return;
        }

        SectionSettingRecord::deleteAll([
            'sectionId' => $section->id,
            'siteId' => $site->id,
        ]);

        $this->invalidateSectionOutput($section->id);
    }

    /**
     * Refresh everything a section setting shows up in: the section's cached
     * entry Markdown (its label is in their front matter, its template
     * renders them), `/llms.txt`, and the section's listing pages.
     *
     * Saving the settings page flushes the data cache anyway, but a change
     * that arrives through `project-config/apply` on deploy only reaches
     * these handlers, so without this an enabled toggle or a new label
     * waited out the cache TTL there.
     */
    private function invalidateSectionOutput(int $sectionId): void
    {
        $this->markdownService->invalidateSectionCache($sectionId);
        $this->indexCacheService->markStale($sectionId);
    }

    /**
     * Prune orphaned section settings from project config when a site is deleted.
     *
     * Craft leaves nested plugin config behind on site deletion; the matching DB
     * rows are already dropped via the section_settings siteId foreign key.
     */
    public function handleDeletedSite(DeleteSiteEvent $event): void
    {
        $projectConfig = Craft::$app->getProjectConfig();

        // Project config is read-only while it is being applied; the source
        // environment is responsible for the removal in that case.
        if ($projectConfig->readOnly) {
            return;
        }

        $siteUid = $event->site->uid;
        $sectionSettings = $projectConfig->get(self::PROJECT_CONFIG_PATH) ?? [];

        foreach (array_keys($sectionSettings) as $sectionUid) {
            $projectConfig->remove(self::PROJECT_CONFIG_PATH . ".{$sectionUid}.{$siteUid}");
        }
    }

    /**
     * Register cache invalidation on entry save
     */
    private function registerCacheInvalidation(): void
    {
        // These events fire inside the change's database transaction. The
        // work waits for it to end: run earlier, a rebuild in another
        // request could read the data from before the change and store it
        // after the change was applied to the copies, and the build locks
        // the work takes would stay held until the commit (Craft releases a
        // lock taken inside a transaction only when it ends), so requests
        // needing a cold build would wait on the transaction. Outside a
        // transaction the work runs at once. On Craft 5 it also runs after a
        // rollback, which at worst rebuilds a copy that didn't need it.
        //
        // Craft 6 saves inside Laravel transactions, which the Yii2
        // adapter's onAfterTransaction() never sees end, so the work would
        // never run; Laravel's own afterCommit() hook is used there instead.
        $afterTransaction = function(callable $work): void {
            if (self::isCraft6()) {
                \call_user_func('app', 'db')->afterCommit($work);

                return;
            }

            Craft::$app->getDb()->onAfterTransaction($work);
        };

        Event::on(
            Entry::class,
            Element::EVENT_AFTER_SAVE,
            function(ModelEvent $event) use ($afterTransaction) {
                /** @var Entry $entry */
                $entry = $event->sender;
                $afterTransaction(fn() => $this->markdownService->invalidateEntryCache($entry));
            },
        );

        Event::on(
            Entry::class,
            Element::EVENT_AFTER_DELETE,
            function(Event $event) use ($afterTransaction) {
                /** @var Entry $entry */
                $entry = $event->sender;
                $afterTransaction(fn() => $this->markdownService->invalidateEntryCache($entry, true));
            },
        );

        // Deleting a section or entry type trashes its entries in bulk,
        // without the per-entry events above, so their lines would stay in
        // the stored copies until the TTL. Drop the copies instead: a
        // rebuild is simpler than finding every trashed entry's line. An
        // entry type can belong to any section, so it drops every copy.
        Event::on(
            Entries::class,
            Entries::EVENT_AFTER_DELETE_SECTION,
            function(SectionEvent $event) use ($afterTransaction) {
                $section = $event->section;
                $afterTransaction(fn() => $this->indexCacheService->dropCopies($section));
            },
        );

        Event::on(
            Entries::class,
            Entries::EVENT_AFTER_DELETE_ENTRY_TYPE,
            function(EntryTypeEvent $event) use ($afterTransaction) {
                $afterTransaction(fn() => $this->indexCacheService->dropCopies(null, true));
            },
        );

        // "Delete for site" removes the entry's row for that site before
        // resaving it on the others, so the after-save handler above can't
        // find it on the site it left. Capture it while it's still there,
        // and strip its line once the delete has happened.
        Event::on(
            Elements::class,
            Elements::EVENT_BEFORE_DELETE_FOR_SITE,
            function(ElementEvent $event) {
                if ($event->element instanceof Entry) {
                    $this->indexCacheService->captureEntryForSite($event->element);
                }
            },
        );

        Event::on(
            Elements::class,
            Elements::EVENT_AFTER_DELETE_FOR_SITE,
            function(ElementEvent $event) use ($afterTransaction) {
                $entry = $event->element;
                if ($entry instanceof Entry) {
                    $afterTransaction(fn() => $this->indexCacheService->removeCapturedEntry($entry));
                }
            },
        );

        // The Site Description setting can be a template that reads a global
        // set, so an editor's change to one must reach /llms.txt without
        // waiting out the cache TTL.
        Event::on(
            GlobalSet::class,
            Element::EVENT_AFTER_SAVE,
            function(ModelEvent $event) use ($afterTransaction) {
                $afterTransaction(fn() => $this->llmsTxtService->invalidateCache());
            },
        );

        // While the plugin is disabled in Craft its listeners don't run, so
        // the stored copies miss every change made meanwhile. Drop them on
        // the way out and again on the way back in (the second covers a
        // plugin disabled before this version). Enabling it through a
        // project config apply fires neither event; a deploy script can run
        // `craft llm-ready/indexes/regenerate`.
        foreach ([Plugins::EVENT_AFTER_DISABLE_PLUGIN, Plugins::EVENT_AFTER_ENABLE_PLUGIN] as $pluginEvent) {
            Event::on(
                Plugins::class,
                $pluginEvent,
                function(PluginEvent $event) use ($afterTransaction) {
                    if ($event->plugin->getHandle() === $this->getHandle()) {
                        $afterTransaction(fn() => $this->indexCacheService->dropCopies(null, true));
                    }
                },
            );
        }
    }
}
