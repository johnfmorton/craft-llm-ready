<?php

declare(strict_types=1);

namespace johnfmorton\llmready\models;

use Craft;
use craft\base\Model;

/**
 * LLM Ready plugin settings
 */
class Settings extends Model
{
    /** @var bool Whether the plugin is globally enabled */
    public bool $enabled = true;

    /** @var bool Whether to add X-Robots-Tag: noindex to markdown responses */
    public bool $noindexHeader = true;

    /** @var bool Whether to auto-inject <link rel="alternate"> discovery tags */
    public bool $autoInjectDiscoveryTag = true;

    /** @var bool Whether to auto-inject an HTTP Link header pointing at the Markdown alternate */
    public bool $autoInjectLinkHeader = true;

    /** @var bool Whether to serve markdown via Accept: text/markdown header */
    public bool $enableContentNegotiation = true;

    /** @var bool Whether to serve /llms.txt and /.well-known/llms.txt */
    public bool $enableLlmsTxt = true;

    /**
     * Whether to serve Markdown on the canonical URL to known AI bot
     * user-agents.
     *
     * Defaults to false: varying the canonical URL's response by User-Agent
     * cannot be made both cache-correct and cache-efficient. Declaring
     * `Vary: User-Agent` would be correct but has effectively unbounded
     * cardinality, so shared caches (Cloudflare among them) ignore it for
     * HTML — which is what made this a cache-poisoning vector. Crawlers are
     * served through the `.md` URL and the discovery tag/header instead,
     * each of which is its own cacheable URL.
     *
     * Safe to turn on for origin-only sites with no shared cache in front.
     *
     * @var bool
     */
    public bool $enableUserAgentDetection = false;

    /** @var string CSS selectors for smart content extraction (comma-separated) */
    public string $contentSelector = 'main, article, [role="main"], .content, #content';

    /** @var string CSS selectors for elements to remove before extraction (comma-separated) */
    public string $excludeSelector = '';

    /**
     * Rewrite a link that wraps a whole card (image, heading, date) as one
     * line before conversion: the heading as the link text, the rest as
     * plain text after it. Links holding only inline content are untouched.
     *
     * @var bool
     */
    public bool $flattenCardLinks = true;

    /**
     * The elements removed during Markdown conversion when nothing else is
     * configured. A constant so the settings page can show it as the field's
     * placeholder and the converter can fall back to it.
     */
    public const DEFAULT_EXCLUDE_ELEMENTS = 'script, style, nav, footer, header, audio, video, iframe, form, svg';

    /**
     * HTML elements to remove from the extracted content during Markdown
     * conversion, together with everything inside them. Comma-separated tag
     * names (spaces also accepted, the converter's own format); an empty
     * string removes nothing. Passed to league/html-to-markdown as
     * `remove_nodes`, which wants them space-separated — see getExcludeElements().
     *
     * @var string
     */
    public string $excludeElements = self::DEFAULT_EXCLUDE_ELEMENTS;

    /**
     * Extra options for league/html-to-markdown's HtmlConverter, merged over
     * the plugin's own (`strip_tags`, `header_style`, `remove_nodes`) so a
     * key here wins — a `remove_nodes` key replaces $excludeElements. Intended to
     * be set in config/llm-ready.php, not the control panel.
     *
     * @see https://github.com/thephpleague/html-to-markdown#configuration-options
     * @var array<string, mixed>
     */
    public array $htmlConverterOptions = [];

    /** @var string[] Additional bot user-agent strings to detect (appended to the defaults) */
    public array $additionalBotUserAgents = [];

    /**
     * Full replacement for the built-in default bot user-agent list. When
     * non-empty, these are used instead of DetectionService::BOT_USER_AGENTS.
     * Intended to be set in config/llm-ready.php, not the control panel.
     *
     * @var string[]
     */
    public array $botUserAgents = [];

    /**
     * Bot user-agent strings to remove from the effective list — lets you drop
     * a specific default (e.g. one you don't want) without copying the whole
     * list. Intended to be set in config/llm-ready.php, not the control panel.
     *
     * @var string[]
     */
    public array $excludeBotUserAgents = [];

    /** @var string Site title for llms.txt H1 heading (empty = site name) */
    public string $llmsTxtTitle = '';

    /** @var string Site description for llms.txt header blockquote */
    public string $llmsTxtIntro = '';

    /** @var int Most recent entries listed per section in llms.txt (0 = every entry) */
    public int $llmsTxtEntryLimit = 50;

    /** @var int Most recent entries listed on a section's listing page, e.g. /blog.md (0 = every entry) */
    public int $listingPageEntryLimit = 100;

    /** @var string Field handle for entry descriptions in llms.txt (empty = auto-extract) */
    public string $descriptionField = '';

    /** @var string Field handle/path used as the front-matter title (empty = entry.title) */
    public string $titleField = '';

    /** @var string Author name written to front matter for every entry (empty = use entry's author) */
    public string $authorOverride = '';

    /** @var int Cache TTL in seconds (0 = no caching) */
    public int $cacheTtl = 3600;

    /** @var bool Whether to enable analytics logging */
    public bool $enableAnalytics = false;

    /**
     * Whether to inject the WebMCP tool script on site pages, registering
     * read-only tools (`get-page-content`, `get-site-overview`) for
     * in-browser AI agents.
     *
     * Off by default while the WebMCP API is in origin trial: real visitors
     * need the site to serve an origin trial token (see
     * $webMcpOriginTrialToken), and local testing needs Chrome 150+ with the
     * `chrome://flags#enable-webmcp-testing` flag. Browsers without the API are
     * unaffected either way — the script is a silent no-op there.
     *
     * @var bool
     */
    public bool $enableWebMcp = false;

    /**
     * Whether to inject the WebMCP bootstrap automatically on site pages
     * (when $enableWebMcp is on). Turn off to place it yourself with
     * `{{ craft.llmReady.webMcp() }}` — for custom routes, templates rendered
     * outside Craft's page pipeline, or full control over script placement.
     *
     * @var bool
     */
    public bool $autoInjectWebMcp = true;

    /**
     * Chrome/Edge Origin Trial token for the WebMCP API, injected as a
     * `<meta http-equiv="origin-trial">` tag on pages that carry the tool
     * script. Tokens are issued per origin at
     * https://developer.chrome.com/origintrials/, so a multi-site install
     * whose sites live on different domains needs one per site: in
     * config/llm-ready.php the value may be an array keyed by site handle
     * (`['default' => 'A0x…', 'fr' => 'A0y…']`); a site with no entry gets
     * no tag. The control panel field holds a single token for every site.
     * Leave empty for flag-based local testing.
     *
     * @var string|array<string, mixed>
     */
    public string|array $webMcpOriginTrialToken = '';

    /** @var int Number of days to retain analytics data */
    public int $analyticsRetentionDays = 90;

    public function rules(): array
    {
        return [
            [['enabled', 'noindexHeader', 'autoInjectDiscoveryTag', 'autoInjectLinkHeader', 'enableContentNegotiation', 'enableUserAgentDetection', 'enableAnalytics', 'flattenCardLinks', 'enableWebMcp', 'autoInjectWebMcp'], 'boolean'],
            [['contentSelector', 'excludeSelector', 'excludeElements', 'llmsTxtTitle', 'llmsTxtIntro', 'descriptionField', 'titleField', 'authorOverride'], 'string'],
            [['excludeElements'], 'validateExcludeElements'],
            [['htmlConverterOptions'], 'validateHtmlConverterOptions'],
            [['webMcpOriginTrialToken'], 'validateOriginTrialToken'],
            [['cacheTtl', 'llmsTxtEntryLimit', 'listingPageEntryLimit'], 'integer', 'min' => 0],
            ['analyticsRetentionDays', 'integer', 'min' => 1],
            [['additionalBotUserAgents', 'botUserAgents', 'excludeBotUserAgents'], 'each', 'rule' => ['string']],
        ];
    }
    /**
     * The origin trial token for a site: the configured string, or the
     * matching entry of a per-site array. Empty when none applies.
     *
     * @param string|null $siteHandle Defaults to the current site.
     */
    public function getWebMcpOriginTrialToken(?string $siteHandle = null): string
    {
        $token = $this->webMcpOriginTrialToken;
        if (is_string($token)) {
            return trim($token);
        }

        $siteHandle ??= Craft::$app->getSites()->getCurrentSite()->handle;
        $value = $token[$siteHandle] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * A token is a string, or (from config/llm-ready.php) an array of
     * strings keyed by site handle.
     */
    public function validateOriginTrialToken(string $attribute): void
    {
        $value = $this->$attribute;
        if (is_string($value)) {
            return;
        }

        foreach ($value as $handle => $token) {
            if (!is_string($handle) || !is_string($token)) {
                $this->addError($attribute, Craft::t('llm-ready', 'Per-site origin trial tokens must be an array of strings keyed by site handle.'));
                return;
            }
        }
    }

    /**
     * The Excluded Elements list as league/html-to-markdown's `remove_nodes`
     * option expects it: lower-case tag names separated by single spaces.
     */
    public function getExcludeElements(): string
    {
        return implode(' ', self::parseTagList($this->excludeElements));
    }

    /**
     * Split a list of tag names written with spaces and/or commas into
     * unique lower-case tag names, in the order given.
     *
     * @return string[]
     */
    public static function parseTagList(string $list): array
    {
        $tags = preg_split('/[\s,]+/', strtolower(trim($list)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique($tags));
    }

    /**
     * Excluded Elements holds tag names only. Anything else — a class, an ID,
     * an attribute selector — belongs in Exclude Selector, and the message
     * says so.
     */
    public function validateExcludeElements(string $attribute): void
    {
        $invalid = array_filter(
            self::parseTagList($this->$attribute),
            fn(string $tag): bool => !preg_match('/^[a-z][a-z0-9-]*$/', $tag),
        );

        if ($invalid !== []) {
            $this->addError($attribute, Craft::t('llm-ready', 'Excluded Elements takes a comma-separated list of HTML tag names. Not a tag name: {tags}. Use Exclude Selector for classes, IDs and attributes.', [
                'tags' => implode(', ', $invalid),
            ]));
        }
    }

    /**
     * htmlConverterOptions (from config/llm-ready.php) must be keyed by
     * option name.
     */
    public function validateHtmlConverterOptions(string $attribute): void
    {
        foreach (array_keys($this->$attribute) as $key) {
            if (!is_string($key) || $key === '') {
                $this->addError($attribute, Craft::t('llm-ready', 'htmlConverterOptions must be an array keyed by HtmlConverter option name.'));
                return;
            }
        }
    }
}
