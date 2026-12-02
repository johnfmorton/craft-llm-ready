<?php

declare(strict_types=1);

namespace johnfmorton\llmready\services;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\web\Request;
use DateTime;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\TransferStats;
use johnfmorton\llmready\LlmReady;
use johnfmorton\llmready\records\CacheCheckRecord;
use Psr\Http\Message\ResponseInterface;
use yii\base\Component;

/**
 * Detects whether a shared cache sits in front of the site (issue #33).
 *
 * "AI Bot User-Agent Detection" is safe on origin-only sites and unsafe
 * behind a caching edge, because a `User-Agent`-varying response on the
 * canonical URL can be stored by a shared cache and replayed to real
 * visitors as raw Markdown (#24). Most of the evidence needed to make that
 * call is available to the plugin, so it shouldn't be the site owner's
 * homework. Three tiers:
 *
 * - Tier 1: inspect the current request's headers for proxy fingerprints
 *   (CF-Ray, Fastly-Client-IP, X-Varnish, X-Azure-FDID, Via, …). Free, no
 *   network.
 * - Tier 2: read the configuration of page caches running inside Craft
 *   (Blitz). Cache headers never reach an in-Craft cache, so this asks the
 *   plugin directly rather than inferring.
 * - Tier 3: an active probe — request a public URL twice with a browser
 *   User-Agent and look for cache-hit evidence on the second response. The
 *   only actual proof, and the only tier that costs a network request, so
 *   it runs behind a button.
 *
 * Results are persisted per `CRAFT_ENVIRONMENT` (in the DB, never project
 * config — this is environment state that must not sync), so a developer in
 * dev can see what the last check in production found.
 *
 * The one thing every consumer of these results must respect: absence of
 * evidence is not absence of a cache. An nginx `proxy_cache`, or a Varnish
 * configured not to add `Via`, is invisible to every tier here. A positive
 * detection is confident; a negative one is only "nothing detected".
 */
class CacheDetectionService extends Component
{
    /**
     * Finding levels. A `warning` is confident evidence of a shared cache or
     * CDN edge; a `notice` is a signal worth knowing about that doesn't by
     * itself prove caching (e.g. a generic `Via` proxy).
     */
    public const LEVEL_WARNING = 'warning';
    public const LEVEL_NOTICE = 'notice';

    /**
     * Probe verdicts.
     */
    public const PROBE_HIT = 'hit';       // second response was served from cache — proof
    public const PROBE_PROXY = 'proxy';   // a proxy/CDN answered, but no cache hit observed
    public const PROBE_NONE = 'none';     // no evidence either way
    public const PROBE_ERROR = 'error';   // the probe could not complete

    /**
     * Request headers a proxying edge stamps on its way to the origin,
     * grouped by the cache they identify. Header presence is the signal;
     * values are recorded as evidence.
     *
     * Deliberately absent: `X-Forwarded-For` and friends — every load
     * balancer adds those, caching or not, so they prove nothing here.
     *
     * @var array<array{label: string, headers: string[]}>
     */
    private const HEADER_SIGNATURES = [
        [
            'label' => 'Cloudflare (proxied)',
            'headers' => ['CF-Ray', 'CF-Connecting-IP', 'CF-Visitor', 'CF-IPCountry', 'CF-Worker'],
        ],
        [
            'label' => 'Fastly',
            'headers' => ['Fastly-Client-IP', 'Fastly-FF', 'Fastly-SSL'],
        ],
        [
            'label' => 'Varnish',
            'headers' => ['X-Varnish'],
        ],
        [
            'label' => 'Akamai (or another CDN in enterprise mode)',
            'headers' => ['True-Client-IP', 'Akamai-Origin-Hop'],
        ],
        [
            // Front Door stamps these on every request it forwards, caching
            // or not — caching is a per-route switch there, so the origin
            // can't tell from the request whether this route caches. The
            // probe can: Front Door's X-Cache vocabulary says so.
            'label' => 'Azure Front Door',
            'headers' => ['X-Azure-FDID', 'X-Azure-Ref', 'X-Azure-SocketIP', 'X-Azure-ClientIP'],
        ],
    ];

    /**
     * The User-Agent the active probe sends. A plausible desktop browser —
     * NEVER a bot UA. A bot-UA probe would generate exactly the Markdown
     * response this feature exists to keep out of shared caches; the
     * diagnostic would cause the bug it is diagnosing. A browser-UA probe
     * can only ever cause HTML to be cached, which is harmless.
     */
    private const PROBE_REFUSED_MESSAGE = 'The probe can only request this site’s own URLs or public addresses, and that host resolves to a private, loopback or reserved address.';

    /** Redirects the probe follows, each one checked like the first URL. */
    private const PROBE_MAX_REDIRECTS = 3;

    private const PROBE_USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';

    /**
     * `CF-Cache-Status` values that mean Cloudflare served the response from
     * its cache rather than the origin.
     */
    private const CF_CACHE_HIT_STATUSES = ['HIT', 'STALE', 'UPDATING', 'REVALIDATED'];

    /**
     * Azure Front Door's `X-Cache` vocabulary, which it attaches to every
     * response. Unlike a bare `HIT`/`MISS`, these also say *why* a response
     * wasn't cached — and two of them mean caching is not happening on this
     * route at all, which is the opposite of "a cache layer is present".
     *
     * @var array<string, array{0: bool, 1: string}> status => [is a hit, meaning]
     */
    private const FRONT_DOOR_CACHE_STATUSES = [
        'TCP_HIT' => [true, 'Azure Front Door served this from its cache.'],
        'TCP_REMOTE_HIT' => [true, 'Azure Front Door served this from its cache (on a neighbouring edge).'],
        'TCP_MISS' => [false, 'caching is enabled on this Azure Front Door route; the cache missed in this test.'],
        'CONFIG_NOCACHE' => [false, 'Azure Front Door is in front of this URL, but caching is disabled on its route.'],
        'PRIVATE_NOSTORE' => [false, 'Azure Front Door is in front of this URL, but the origin marked this response private or no-store, so it was not cached.'],
    ];

    /**
     * The current environment name (`CRAFT_ENVIRONMENT`), bounded to the DB
     * column length.
     */
    public function getCurrentEnvironment(): string
    {
        $env = Craft::$app->env ?? 'unknown';

        return mb_substr($env, 0, 64);
    }

    /**
     * Whether this looks like the production environment. Craft's
     * convention is `CRAFT_ENVIRONMENT=production` (the starter `.env`
     * ships `dev`, `staging`, `production`), so anything not starting with
     * "prod" is treated as non-production. Used to steer the user towards
     * probing the production URL: a CDN or page cache usually exists only
     * there, so a local check says little about the live site.
     */
    public function isProductionEnvironment(): bool
    {
        return str_starts_with(strtolower($this->getCurrentEnvironment()), 'prod');
    }

    /**
     * The URL the probe targets when none is supplied — used to prefill the
     * probe URL field in the UI.
     */
    public function getDefaultProbeUrl(): string
    {
        try {
            return Craft::$app->getSites()->getPrimarySite()->getBaseUrl() ?? '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Everything the settings banner and the utility need: a fresh passive
     * evaluation of this environment (persisted as a side effect), the
     * stored results from other environments, and this environment's last
     * probe result.
     *
     * @return array{
     *     currentEnv: string,
     *     findings: array<array{level: string, label: string, evidence: string}>,
     *     otherResults: array<array{environment: string, findings: array, passiveDate: DateTime|null, probe: array|null, probeDate: DateTime|null}>,
     *     probe: array|null,
     *     probeDate: DateTime|null,
     *     probeDefaultUrl: string,
     *     status: array{level: string, text: string, title: string, detail: string},
     *     isProduction: bool,
     * }
     */
    public function getCheckData(): array
    {
        $currentEnv = $this->getCurrentEnvironment();
        $findings = $this->evaluateCurrentEnvironment();

        $otherResults = [];
        $currentProbe = null;
        $currentProbeDate = null;

        foreach ($this->getStoredResults() as $result) {
            if ($result['environment'] === $currentEnv) {
                $currentProbe = $result['probe'];
                $currentProbeDate = $result['probeDate'];
            } else {
                $otherResults[] = $result;
            }
        }

        return [
            'currentEnv' => $currentEnv,
            'findings' => $findings,
            'otherResults' => $otherResults,
            'probe' => $currentProbe,
            'probeDate' => $currentProbeDate,
            'probeDefaultUrl' => $this->getDefaultProbeUrl(),
            'status' => $this->getStatus($findings, $currentProbe),
            'isProduction' => $this->isProductionEnvironment(),
        ];
    }

    /**
     * Run the passive tiers (1 and 2) for the current environment and
     * persist the result keyed by environment name.
     *
     * @return array<array{level: string, label: string, evidence: string}>
     */
    public function evaluateCurrentEnvironment(): array
    {
        $findings = [];

        $request = Craft::$app->getRequest();
        if ($request instanceof Request) {
            $findings = $this->inspectRequestHeaders($request);
        }

        $findings = array_merge($findings, $this->inspectPageCaches());

        $this->persist($this->getCurrentEnvironment(), passive: ['findings' => $findings]);

        return $findings;
    }

    /**
     * Tier 1: look for proxy fingerprints in the current request's headers.
     *
     * This cleanly separates the two Cloudflare modes, which is the
     * distinction that matters most in practice: DNS-only Cloudflare never
     * touches their edge and sends no `CF-*` headers; orange-cloud proxying
     * always does. A site that is safe today starts reporting a warning the
     * moment the proxy is switched on — exactly when the owner needs to know.
     *
     * @return array<array{level: string, label: string, evidence: string}>
     */
    public function inspectRequestHeaders(Request $request): array
    {
        $findings = [];
        $headers = $request->getHeaders();

        foreach (self::HEADER_SIGNATURES as $signature) {
            $seen = [];
            foreach ($signature['headers'] as $name) {
                $value = $headers->get($name);
                if ($value !== null && $value !== '') {
                    $seen[] = "{$name}: " . $this->truncate($value);
                }
            }

            if ($seen !== []) {
                $findings[] = [
                    'level' => self::LEVEL_WARNING,
                    'label' => $signature['label'],
                    'evidence' => 'This request arrived with ' . implode(', ', $seen) . ' — stamped by the proxy on its way to the origin.',
                ];
            }
        }

        // CDN-Loop (RFC 8586) names the CDN in its value.
        $cdnLoop = $headers->get('CDN-Loop');
        if ($cdnLoop !== null && $cdnLoop !== '' && !(stripos($cdnLoop, 'cloudflare') !== false && $this->alreadyFound($findings, 'Cloudflare'))) {
            $findings[] = [
                'level' => self::LEVEL_WARNING,
                'label' => 'CDN proxy',
                'evidence' => 'This request arrived with CDN-Loop: ' . $this->truncate($cdnLoop) . ' — a CDN identified itself per RFC 8586.',
            ];
        }

        // Surrogate-Capability exists to announce a caching surrogate.
        $surrogate = $headers->get('Surrogate-Capability');
        if ($surrogate !== null && $surrogate !== '') {
            $findings[] = [
                'level' => self::LEVEL_WARNING,
                'label' => 'Caching surrogate',
                'evidence' => 'This request arrived with Surrogate-Capability: ' . $this->truncate($surrogate) . ' — a surrogate cache announced itself.',
            ];
        }

        // A generic Via proves a proxy, not a cache — unless it names one.
        $via = $headers->get('Via');
        if ($via !== null && $via !== '') {
            $isVarnish = stripos($via, 'varnish') !== false;
            // Front Door sends `Via: 1.1 Azure`; only report it here if the
            // X-Azure-* signature above didn't already.
            $isAzure = stripos($via, 'azure') !== false;
            if ($isVarnish) {
                $findings[] = [
                    'level' => self::LEVEL_WARNING,
                    'label' => 'Varnish',
                    'evidence' => 'This request arrived with Via: ' . $this->truncate($via) . ' — Varnish identified itself.',
                ];
            } elseif ($isAzure) {
                if (!$this->alreadyFound($findings, 'Azure Front Door')) {
                    $findings[] = [
                        'level' => self::LEVEL_WARNING,
                        'label' => 'Azure Front Door',
                        'evidence' => 'This request arrived with Via: ' . $this->truncate($via) . ' — Azure Front Door identified itself.',
                    ];
                }
            } else {
                $findings[] = [
                    'level' => self::LEVEL_NOTICE,
                    'label' => 'Proxy (Via header)',
                    'evidence' => 'This request arrived with Via: ' . $this->truncate($via) . ' — a proxy is in the request path. Whether it caches is unknown; treat it as unsafe unless you know otherwise.',
                ];
            }
        }

        return $findings;
    }

    /**
     * Tier 2: page caches running inside Craft. These never see the
     * response's cache headers, so their own configuration is read directly
     * — which makes this the most reliable tier: it inspects real settings
     * rather than inferring from traffic.
     *
     * @return array<array{level: string, label: string, evidence: string}>
     */
    public function inspectPageCaches(): array
    {
        $findings = [];

        $blitzClass = '\putyourlightson\blitz\Blitz';
        if (!class_exists($blitzClass) || !Craft::$app->getPlugins()->isPluginEnabled('blitz')) {
            return $findings;
        }

        try {
            $blitzSettings = $blitzClass::$plugin->settings;
            $cachingEnabled = (bool)($blitzSettings->cachingEnabled ?? false);
            $cacheNonHtml = (bool)($blitzSettings->cacheNonHtmlResponses ?? false);

            if (!$cachingEnabled) {
                return $findings;
            }

            if ($cacheNonHtml) {
                // The setting that removes Blitz's incidental protection
                // (#30): Blitz decides what to store from the response
                // *format*, and the negotiated Markdown response is
                // FORMAT_RAW — spared only while this stays off. LLM Ready
                // opts out of Blitz caching at runtime as well, but this
                // environment should be treated as cache-fronted.
                $findings[] = [
                    'level' => self::LEVEL_WARNING,
                    'label' => 'Blitz (caching non-HTML responses)',
                    'evidence' => 'Blitz is installed with cacheNonHtmlResponses enabled. Blitz decides what to store from the response format, not Cache-Control, so this is the setting that lets non-HTML responses be stored under canonical URIs. LLM Ready opts out at runtime, but treat this environment as having a page cache in front.',
                ];
            } else {
                // On a Blitz cache hit the request never reaches Craft, so
                // User-Agent detection silently doesn't run for cached pages
                // — worth knowing even though nothing is served incorrectly.
                $findings[] = [
                    'level' => self::LEVEL_NOTICE,
                    'label' => 'Blitz page cache active',
                    'evidence' => 'Blitz is caching HTML pages. Its default configuration does not store the Markdown response, and LLM Ready opts out of Blitz caching at runtime — but an AI bot requesting a page Blitz has already cached receives the cached HTML, so User-Agent detection will not fire on those hits.',
                ];
            }
            // PHPStan resolves nothing through the dynamic class string and
            // so sees no throw above, but Yii's __get() raises
            // UnknownPropertyException for a component that isn't defined —
            // exactly the Blitz API change this guards against.
            // @phpstan-ignore catch.neverThrown
        } catch (\Throwable $e) {
            $findings[] = [
                'level' => self::LEVEL_NOTICE,
                'label' => 'Blitz (settings unreadable)',
                'evidence' => "Blitz is installed but its settings could not be read ({$e->getMessage()}). Check its cacheNonHtmlResponses setting manually.",
            ];
        }

        return $findings;
    }

    /**
     * GET a probe URL, following up to PROBE_MAX_REDIRECTS redirects by hand.
     * Every URL, the first and each redirect target, must pass
     * {@see resolveProbeTarget()}. cURL connects only to the address that was
     * checked, whatever DNS answers by then, and afterwards the address it
     * actually connected to must be public too.
     *
     * @throws ProbeTargetException if a URL may not be probed.
     */
    private function fetchProbeUrl(\GuzzleHttp\ClientInterface $client, string $url): ResponseInterface
    {
        for ($hop = 0; ; $hop++) {
            $target = $this->resolveProbeTarget($url);
            $connectedIp = null;
            $options = [
                'on_stats' => function(TransferStats $stats) use (&$connectedIp): void {
                    $ip = $stats->getHandlerStat('primary_ip');
                    $connectedIp = is_string($ip) ? $ip : null;
                },
            ];
            if ($target['connectTo'] !== null) {
                $options['curl'] = [CURLOPT_CONNECT_TO => [$target['connectTo']]];
            }

            $response = $client->request('GET', $url, $options);

            // Fails closed: a transport that can't report the address it
            // connected to (no cURL, or a proxy in between) can't show it was
            // public.
            if (!$target['ownSite'] && ($connectedIp === null || !$this->isPublicIp(trim($connectedIp, '[]')))) {
                throw new ProbeTargetException(self::PROBE_REFUSED_MESSAGE);
            }
            $location = $response->getHeaderLine('Location');

            if ($response->getStatusCode() < 300 || $response->getStatusCode() >= 400 || $location === '') {
                return $response;
            }

            if ($hop >= self::PROBE_MAX_REDIRECTS) {
                throw new ProbeTargetException('The probe URL redirected too many times.');
            }

            $url = (string) UriResolver::resolve(new Uri($url), new Uri($location));
        }
    }

    /**
     * Check that a URL may be probed: one of this install's own site URLs
     * (same scheme, host and port, and a base URL fixed by configuration), or
     * a host whose every address is public. Loopback, private, link-local and
     * reserved addresses are refused, so the probe can't be used to reach
     * services on the server's own network.
     *
     * @return array{connectTo: string|null, ownSite: bool} `connectTo` is a
     * CURLOPT_CONNECT_TO entry sending every connection to the checked
     * address (null for an own site or an IP literal).
     * @throws ProbeTargetException if the URL may not be probed.
     */
    private function resolveProbeTarget(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new ProbeTargetException('The probe URL must be a full http:// or https:// URL.');
        }

        // `example.com.` names the same host to DNS but not to every check
        // below; nobody needs the dot to probe a site.
        if (str_ends_with($host, '.')) {
            throw new ProbeTargetException('The probe URL’s host name can’t end with a dot.');
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        if ($this->isOwnSiteUrl($scheme, $host, $port)) {
            return ['connectTo' => null, 'ownSite' => true];
        }

        $refused = new ProbeTargetException(self::PROBE_REFUSED_MESSAGE);

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!$this->isPublicIp($host)) {
                throw $refused;
            }

            return ['connectTo' => null, 'ownSite' => false];
        }

        $addresses = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        if ($addresses === []) {
            throw new ProbeTargetException('The probe couldn’t resolve that host name.');
        }

        foreach ($addresses as $address) {
            if (!$this->isPublicIp($address)) {
                throw $refused;
            }
        }

        $pinned = str_contains($addresses[0], ':') ? "[{$addresses[0]}]" : $addresses[0];

        // Empty host and port match any spelling of the request's host, so
        // cURL can't fall back to a fresh DNS lookup.
        return ['connectTo' => "::{$pinned}:{$port}", 'ownSite' => false];
    }

    private function isPublicIp(string $ip): bool
    {
        // IPv4-mapped IPv6 (::ffff:127.0.0.1) is judged by its IPv4 address.
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m)) {
            $ip = $m[1];
        }

        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE,
        ) !== false;
    }

    /**
     * Whether scheme, host and port match one of this install's sites. A
     * base URL taken from the request's Host header doesn't count, since the
     * user could choose it.
     */
    private function isOwnSiteUrl(string $scheme, string $host, int $port): bool
    {
        $markdownService = LlmReady::getInstance()->markdownService;

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $baseUrl = (string) $site->getBaseUrl();
            $siteScheme = strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME));
            $siteHost = strtolower(trim((string) parse_url($baseUrl, PHP_URL_HOST), '[]'));
            $sitePort = (int) (parse_url($baseUrl, PHP_URL_PORT) ?? ($siteScheme === 'https' ? 443 : 80));

            if ($siteScheme === $scheme && $siteHost === $host && $sitePort === $port
                && $markdownService->hasFixedBaseUrl($site)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tier 3: the active probe — the only tier that produces actual proof.
     *
     * Requests a URL twice with a browser User-Agent and inspects the second
     * response for cache-hit evidence (`Age > 0`, `X-Cache: HIT`,
     * `X-Cache: TCP_HIT` from Azure Front Door, `CF-Cache-Status: HIT`). A
     * hit proves HTML on canonical URLs is being
     * shared-cached. Proxy fingerprints on either response (e.g.
     * `CF-Cache-Status: DYNAMIC`, `Server: cloudflare`) are recorded even
     * without a hit, since they prove an edge is in the path.
     *
     * Defaults to the primary site's base URL, but accepts any URL — which
     * is what makes this tier useful across the dev/prod split: unlike the
     * passive tiers, which can only see the environment they run in, the
     * probe inspects the *probed server's* response headers. A developer in
     * a local environment can point it at the production URL and learn
     * whether the live edge is proxied or caching, without leaving dev.
     *
     * The result (which records the probed URL) is persisted for the
     * current environment.
     *
     * @return array{verdict: string, url: string, evidence: string[], message: string, cachingSignals?: string[]}
     */
    public function runProbe(?string $url = null): array
    {
        $url = $url !== null && trim($url) !== '' ? trim($url) : null;

        if ($url === null) {
            try {
                $url = Craft::$app->getSites()->getPrimarySite()->getBaseUrl();
            } catch (\Throwable) {
                // fall through to the error result below
            }
        }

        if (!$url) {
            $result = [
                'verdict' => self::PROBE_ERROR,
                'url' => '',
                'evidence' => [],
                'message' => 'No URL to probe — the primary site has no resolvable base URL, and none was supplied.',
            ];
            $this->persist($this->getCurrentEnvironment(), probe: $result);

            return $result;
        }

        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            $result = [
                'verdict' => self::PROBE_ERROR,
                'url' => $url,
                'evidence' => [],
                'message' => 'The probe URL must be a full http:// or https:// URL.',
            ];
            $this->persist($this->getCurrentEnvironment(), probe: $result);

            return $result;
        }

        try {
            $client = Craft::createGuzzleClient([
                'connect_timeout' => 5,
                'timeout' => 10,
                // Followed by hand in fetchProbeUrl(), so every hop is checked.
                'allow_redirects' => false,
                'http_errors' => false,
                'headers' => [
                    'User-Agent' => self::PROBE_USER_AGENT,
                    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                ],
            ]);

            // Two requests to the identical URL: the first may warm the
            // cache, the second is the one that can prove a HIT. No
            // cache-buster — that would defeat the test.
            $this->fetchProbeUrl($client, $url);
            $response = $this->fetchProbeUrl($client, $url);
        } catch (ProbeTargetException $e) {
            $result = [
                'verdict' => self::PROBE_ERROR,
                'url' => $url,
                'evidence' => [],
                'message' => $e->getMessage(),
            ];
            $this->persist($this->getCurrentEnvironment(), probe: $result);

            return $result;
        } catch (\Throwable $e) {
            // The transport's own text (cURL's "Failed to connect to … port …")
            // would tell the user which hosts and ports answer, so it goes to
            // the log only.
            Craft::warning("Cache probe of {$url} failed: {$e->getMessage()}", 'llm-ready');
            $result = [
                'verdict' => self::PROBE_ERROR,
                'url' => $url,
                'evidence' => [],
                'message' => $e instanceof ConnectException
                    ? 'The probe couldn’t reach that URL (timeout, refused connection or DNS failure).'
                    : 'The probe request failed.',
            ];
            $this->persist($this->getCurrentEnvironment(), probe: $result);

            return $result;
        }

        $evidence = [];
        $hit = false;
        // Short phrases for signals that the probed site is *built* to cache
        // its HTML (a page cache answering, s-maxage, a caching CDN route),
        // as opposed to a proxy merely being in the path. Without a hit,
        // these lead the verdict message — they are the finding, and the
        // "no hit observed" caveat should follow them, not bury them.
        $cachingSignals = [];

        $age = $response->getHeaderLine('Age');
        if ($age !== '' && (int)$age > 0) {
            $hit = true;
            $evidence[] = "Age: {$age} — the response had been sitting in a cache for {$age} seconds.";
        }

        $frontDoorSeen = false;
        foreach (['X-Cache', 'X-Page-Cache'] as $name) {
            $value = $response->getHeaderLine($name);
            if ($value === '') {
                continue;
            }

            $statusToken = strtoupper(trim($value));
            $frontDoorStatus = self::FRONT_DOOR_CACHE_STATUSES[$statusToken] ?? null;
            if ($name === 'X-Cache' && $frontDoorStatus !== null) {
                [$isHit, $meaning] = $frontDoorStatus;
                $frontDoorSeen = true;
                $hit = $hit || $isHit;
                $evidence[] = "{$name}: {$value} — {$meaning}";
                if ($statusToken === 'TCP_MISS') {
                    $cachingSignals[] = 'caching is enabled on its Azure Front Door route';
                }
            } elseif (stripos($value, 'hit') !== false) {
                $hit = true;
                $evidence[] = "{$name}: {$value} — a cache reported serving this response.";
            } else {
                $evidence[] = "{$name}: {$value} — a cache layer answered the request.";
                $cachingSignals[] = $name === 'X-Page-Cache'
                    ? 'a page-cache layer answered (X-Page-Cache)'
                    : 'a cache layer answered (X-Cache)';
            }
        }

        $xCacheHits = $response->getHeaderLine('X-Cache-Hits');
        if ($xCacheHits !== '' && (int)$xCacheHits > 0) {
            $hit = true;
            $evidence[] = "X-Cache-Hits: {$xCacheHits} — a Fastly-style cache reported a hit.";
        }

        $cfStatus = $response->getHeaderLine('CF-Cache-Status');
        if ($cfStatus !== '') {
            if (in_array(strtoupper($cfStatus), self::CF_CACHE_HIT_STATUSES, true)) {
                $hit = true;
                $evidence[] = "CF-Cache-Status: {$cfStatus} — Cloudflare served this from its cache.";
            } else {
                $evidence[] = "CF-Cache-Status: {$cfStatus} — Cloudflare is proxying this URL (no cache hit in this test).";
            }
        }

        $server = $response->getHeaderLine('Server');
        if (stripos($server, 'cloudflare') !== false && $cfStatus === '') {
            $evidence[] = "Server: {$server} — Cloudflare is proxying this URL.";
        }

        // Front Door attaches X-Azure-Ref to every response; normally its
        // X-Cache line above already says so, and what the route does.
        $azureRef = $response->getHeaderLine('X-Azure-Ref');
        if ($azureRef !== '' && !$frontDoorSeen) {
            $evidence[] = 'X-Azure-Ref: ' . $this->truncate($azureRef) . ' — Azure Front Door is in front of this URL (no X-Cache status to read).';
        }

        foreach (['Via', 'X-Varnish', 'X-Served-By'] as $name) {
            $value = $response->getHeaderLine($name);
            if ($value !== '') {
                $evidence[] = "{$name}: " . $this->truncate($value) . ' — a proxy or cache identified itself.';
            }
        }

        // An in-Craft page cache on the *probed* site is invisible to Tier 2
        // (which reads local plugin config), but Blitz announces itself by
        // appending to X-Powered-By — the one place it is visible remotely.
        $poweredBy = $response->getHeaderLine('X-Powered-By');
        if (stripos($poweredBy, 'blitz') !== false) {
            $evidence[] = 'X-Powered-By: ' . $this->truncate($poweredBy) . ' — the Blitz page cache is active on the probed site, serving cached HTML on canonical URLs.';
            $cachingSignals[] = 'the Blitz page cache is active';
        }

        // s-maxage only ever addresses shared caches, so its presence means
        // the site is built to have one storing its HTML — even when the
        // cache itself stays silent.
        $cacheControl = $response->getHeaderLine('Cache-Control');
        if (stripos($cacheControl, 's-maxage') !== false) {
            $evidence[] = 'Cache-Control: ' . $this->truncate($cacheControl) . ' — the page declares itself cacheable by shared caches (s-maxage), a directive that only exists for a cache in front.';
            $cachingSignals[] = 'its HTML declares itself shared-cacheable (s-maxage)';
        }

        $status = $response->getStatusCode();
        if ($status >= 400) {
            $evidence[] = "The probe received HTTP {$status} — header evidence above still applies, but the page itself did not load normally.";
        }

        if ($hit) {
            $verdict = self::PROBE_HIT;
            $message = 'Confirmed: the second request was served from a shared cache. HTML on canonical URLs is being shared-cached at the probed site.';
        } elseif ($cachingSignals !== []) {
            // A site that runs a page cache and declares its HTML
            // shared-cacheable is set up to cache, whether or not two probe
            // requests happened to be served from it. The pane's banner
            // states that finding (see getStatus()); this is the caveat.
            $verdict = self::PROBE_PROXY;
            $message = 'No cache hit was observed in this test — a cache can miss twice for many reasons — but the configuration is the evidence.';
        } elseif ($evidence !== []) {
            $verdict = self::PROBE_PROXY;
            $message = 'A proxy or CDN answered this probe, but did not serve it from cache during the test. That does not prove HTML is never cached — a cache can miss twice for many reasons.';
        } else {
            $verdict = self::PROBE_NONE;
            $message = 'No cache evidence in the probe responses. Absence of evidence is not absence of a cache — if you know a cache sits in front of this site, trust that over this result.';
        }

        $result = [
            'verdict' => $verdict,
            'url' => $url,
            'evidence' => $evidence,
            'message' => $message,
            'cachingSignals' => array_values(array_unique($cachingSignals)),
        ];

        $this->persist($this->getCurrentEnvironment(), probe: $result);

        return $result;
    }

    /**
     * The verdict for the Cache check pane header (design 2a).
     *
     * `level` drives which header renders: `none` keeps the quiet title +
     * status-dot row (`text`); `evidence` and `proxy` switch to the warning
     * banner, whose `title` names what was found and where, and whose
     * `detail` is the recommendation itself — "Keep AI Bot User-Agent
     * Detection off …" — so the outcome is never hidden behind a dot.
     *
     * Levels: `evidence` (confident: shared cache confirmed by a probe hit
     * or a warning-level passive finding), `proxy` (something is in the
     * path but caching isn't proven), `none` (inconclusive — deliberately
     * never "safe": absence of evidence is not absence of a cache).
     *
     * @param array<array{level: string, label: string, evidence: string}> $findings
     * @param array{verdict: string, url: string, evidence: string[], message: string, cachingSignals?: string[]}|null $probe
     * @return array{level: string, text: string, title: string, detail: string}
     */
    public function getStatus(array $findings, ?array $probe): array
    {
        $env = $this->getCurrentEnvironment();

        $passiveWarning = false;
        $passiveNotice = false;
        foreach ($findings as $finding) {
            if ($finding['level'] === self::LEVEL_WARNING) {
                $passiveWarning = true;
            } else {
                $passiveNotice = true;
            }
        }

        $probeHit = $probe !== null && $probe['verdict'] === self::PROBE_HIT;
        $probeProxy = $probe !== null && $probe['verdict'] === self::PROBE_PROXY;
        // The probed site is *set up* to cache its HTML (page cache, s-maxage,
        // a caching CDN route) even though no hit was observed — reported
        // with the same confidence as a hit, since the configuration is the
        // evidence. Results stored before this key existed count as proxy-only.
        $probeCaching = $probeProxy && ($probe['cachingSignals'] ?? []) !== [];

        if ($passiveWarning || $probeHit) {
            $level = 'evidence';
            $text = Craft::t('llm-ready', 'Shared cache detected — keep AI Bot User-Agent Detection off');
        } elseif ($passiveNotice || $probeProxy) {
            $level = 'proxy';
            $text = Craft::t('llm-ready', 'Proxy or page-cache evidence — keep AI Bot User-Agent Detection off');
        } else {
            $level = 'none';
            $text = Craft::t('llm-ready', 'No cache evidence — inconclusive');
        }

        $setting = '<strong>' . Craft::t('llm-ready', 'AI Bot User-Agent Detection off') . '</strong>';
        $unlessKnown = Craft::t('llm-ready', 'Keep {setting} unless you know it never caches HTML.', ['setting' => $setting]);

        if ($probeHit || $probeCaching) {
            $title = Craft::t('llm-ready', 'Shared cache detected on the probed site');
            $detail = Craft::t('llm-ready', 'Keep {setting} wherever that site runs.', ['setting' => $setting]);
        } elseif ($passiveWarning) {
            $title = Craft::t('llm-ready', 'Shared cache detected in this environment ({env})', ['env' => $env]);
            $detail = Craft::t('llm-ready', 'Keep {setting} here.', ['setting' => $setting]);
        } elseif ($probeProxy) {
            $title = Craft::t('llm-ready', 'Proxy or CDN detected on the probed site');
            $detail = $unlessKnown;
        } elseif ($passiveNotice) {
            $title = Craft::t('llm-ready', 'Proxy detected in this environment ({env})', ['env' => $env]);
            $detail = $unlessKnown;
        } else {
            $title = '';
            $detail = '';
        }

        return [
            'level' => $level,
            'text' => $text,
            'title' => $title,
            'detail' => $detail,
        ];
    }

    /**
     * All stored per-environment results, decoded.
     *
     * @return array<array{environment: string, findings: array, passiveDate: DateTime|null, probe: array|null, probeDate: DateTime|null}>
     */
    public function getStoredResults(): array
    {
        $results = [];

        /** @var CacheCheckRecord[] $records */
        $records = CacheCheckRecord::find()->orderBy(['environment' => SORT_ASC])->all();

        foreach ($records as $record) {
            $passive = $record->passiveData !== null ? Json::decodeIfJson($record->passiveData) : null;
            $probe = $record->probeData !== null ? Json::decodeIfJson($record->probeData) : null;

            $results[] = [
                'environment' => $record->environment,
                'findings' => is_array($passive) ? ($passive['findings'] ?? []) : [],
                'passiveDate' => $record->passiveDate !== null ? DateTimeHelper::toDateTime($record->passiveDate) ?: null : null,
                'probe' => is_array($probe) ? $probe : null,
                'probeDate' => $record->probeDate !== null ? DateTimeHelper::toDateTime($record->probeDate) ?: null : null,
            ];
        }

        return $results;
    }

    /**
     * Upsert the row for an environment, updating whichever of the passive /
     * probe payloads was supplied.
     */
    private function persist(string $environment, ?array $passive = null, ?array $probe = null): void
    {
        /** @var CacheCheckRecord|null $record */
        $record = CacheCheckRecord::find()->where(['environment' => $environment])->one();

        if ($record === null) {
            $record = new CacheCheckRecord();
            $record->environment = $environment;
        }

        $now = Db::prepareDateForDb(new DateTime());

        if ($passive !== null) {
            $record->passiveData = Json::encode($passive);
            $record->passiveDate = $now;
        }

        if ($probe !== null) {
            $record->probeData = Json::encode($probe);
            $record->probeDate = $now;
        }

        if (!$record->save()) {
            Craft::warning(
                "Could not save cache check result for environment {$environment}: "
                . implode('; ', $record->getFirstErrors()),
                __METHOD__,
            );
        }
    }

    /**
     * Whether a finding with the given label prefix is already present, so
     * a second signal for the same edge (`CDN-Loop: cloudflare` after
     * `CF-Ray`, `Via: 1.1 Azure` after `X-Azure-FDID`) doesn't produce a
     * duplicate.
     *
     * @param array<array{level: string, label: string, evidence: string}> $findings
     */
    private function alreadyFound(array $findings, string $labelPrefix): bool
    {
        foreach ($findings as $finding) {
            if (str_starts_with($finding['label'], $labelPrefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bound a header value for display as evidence.
     */
    private function truncate(string $value): string
    {
        return mb_strlen($value) > 100 ? mb_substr($value, 0, 100) . '…' : $value;
    }
}
