<?php

    namespace Anibalealvarezs\GoogleHubDriver\Drivers;

    use Anibalealvarezs\ApiDriverCore\Classes\AggregationProfileTemplates;
    use Anibalealvarezs\ApiDriverCore\Classes\UniversalEntity;
    use Anibalealvarezs\ApiDriverCore\Classes\MetricProfileTemplates;
    use Anibalealvarezs\ApiDriverCore\Enums\AssetCategory;
    use Anibalealvarezs\ApiDriverCore\Enums\FunnelRole;
    use Anibalealvarezs\ApiDriverCore\Enums\FunnelStage;
    use Anibalealvarezs\ApiDriverCore\Enums\InstanceTier;
    use Anibalealvarezs\ApiDriverCore\Helpers\FieldsNormalizerHelper;
    use Anibalealvarezs\ApiDriverCore\Interfaces\ChanneledAccountableInterface;
    use Anibalealvarezs\ApiDriverCore\Interfaces\AggregationProfileProviderInterface;
    use Anibalealvarezs\ApiDriverCore\Interfaces\CanonicalMetricDictionaryProviderInterface;
    use Anibalealvarezs\ApiDriverCore\Interfaces\FunnelCapabilityProviderInterface;
    use Anibalealvarezs\ApiDriverCore\Interfaces\MetricProfileProviderInterface;
    use Anibalealvarezs\ApiDriverCore\Interfaces\PageableInterface;
    use Anibalealvarezs\ApiDriverCore\Interfaces\QueryClassifiableInterface;
    use Anibalealvarezs\ApiDriverCore\Interfaces\SyncDriverInterface;
    use Anibalealvarezs\ApiDriverCore\Routes\AssetRoutes;
    use Anibalealvarezs\ApiDriverCore\Services\CacheStrategyService;
    use Anibalealvarezs\ApiDriverCore\Services\ConfigSchemaRegistryService;
    use Anibalealvarezs\ApiDriverCore\Traits\HasHierarchicalValidationTrait;
    use Anibalealvarezs\ApiDriverCore\Traits\SyncDriverTrait;
    use Anibalealvarezs\GoogleApi\Services\SearchConsole\SearchConsoleApi;
    use Anibalealvarezs\GoogleHubDriver\Controllers\GoogleAuthController;
    use Anibalealvarezs\GoogleHubDriver\Controllers\ReportController;
    use Anibalealvarezs\GoogleHubDriver\Conversions\GoogleSearchConsoleConvert;
    use Anibalealvarezs\GoogleHubDriver\Helpers\Helpers;
    use Anibalealvarezs\GoogleHubDriver\Traits\GoogleSyncDriverTrait;
    use Carbon\Carbon;
    use DateTime;
    use Exception;
    use Faker\Factory;
    use GuzzleHttp\Exception\GuzzleException;
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpFoundation\Response;
    use Anibalealvarezs\ApiDriverCore\Interfaces\SeederInterface;
    use Anibalealvarezs\ApiDriverCore\Enums\HierarchyType;
    use Anibalealvarezs\GoogleHubDriver\Enums\GoogleChannel;
    use Anibalealvarezs\GoogleHubDriver\Enums\GoogleEntityType;
    use Anibalealvarezs\GoogleHubDriver\Enums\GoogleFeature;

    class SearchConsoleDriver implements SyncDriverInterface, PageableInterface, ChanneledAccountableInterface, MetricProfileProviderInterface, AggregationProfileProviderInterface, CanonicalMetricDictionaryProviderInterface, QueryClassifiableInterface, FunnelCapabilityProviderInterface
    {
        use HasHierarchicalValidationTrait;
        use SyncDriverTrait, GoogleSyncDriverTrait {
            GoogleSyncDriverTrait::storeCredentials insteadof SyncDriverTrait;
            GoogleSyncDriverTrait::getApi insteadof SyncDriverTrait;
            GoogleSyncDriverTrait::boot insteadof SyncDriverTrait;
            GoogleSyncDriverTrait::getCommonConfigKey insteadof SyncDriverTrait;
            GoogleSyncDriverTrait::getDateFilterMapping insteadof SyncDriverTrait;
            GoogleSyncDriverTrait::getProviderLabel insteadof SyncDriverTrait;
            GoogleSyncDriverTrait::getProviderName insteadof SyncDriverTrait;
            GoogleSyncDriverTrait::reset insteadof SyncDriverTrait;
            GoogleSyncDriverTrait::getEnvMapping insteadof SyncDriverTrait;
            GoogleSyncDriverTrait::validateConfig insteadof SyncDriverTrait;
        }

        // Dimensions from legacy GoogleSearchConsoleHelpers
        private static array $allDimensions = ['date', 'query', 'country', 'page', 'device', 'searchAppearance'];
        private static array $optionalDimensions = ['query', 'country', 'device', 'searchAppearance'];

        public const SEARCH_TYPES = ['web', 'webMultimodal', 'image', 'video', 'news', 'discover', 'googleNews'];
        public const DEFAULT_SEARCH_TYPES = ['web'];
        public const SEARCH_SCOPES = ['overall', 'generative_ai'];
        public const DEFAULT_SEARCH_SCOPES = ['overall', 'generative_ai'];
        public const GENERATIVE_AI_SUPPORTED_TYPES = ['web', 'webMultimodal', 'discover'];
        public const GENERATIVE_AI_START_DATE = '2026-05-18';

        public static function normalizeSearchScope(string $scope): string
        {
            return match ($scope) {
                'overall' => 'overall',
                'generative_ai', 'generativeAi' => 'generative_ai',
                default => throw new \InvalidArgumentException('Unsupported GSC search scope: ' . $scope),
            };
        }

        public static function apiScopeValue(string $scope): ?string
        {
            return match (self::normalizeSearchScope($scope)) {
                'generative_ai' => 'generativeAi',
                default => null,
            };
        }

        /**
         * Determine if this driver produces search query/keyword data eligible for classification.
         *
         * @return bool
         */
        public static function supportsQueryClassification(): bool
        {
            return true;
        }

        public static function getFunnelRoles(): array
        {
            return [FunnelRole::ORGANIC_SEARCH];
        }

        public static function getFunnelStageSignals(): array
        {
            return [
                FunnelStage::TOFU->value => [
                    'metrics' => ['impressions', 'clicks'],
                    'query_intent_map' => ['informational'],
                    'exclude_negative' => true,
                ],
                FunnelStage::MOFU->value => [
                    'metrics' => ['clicks', 'impressions'],
                    'query_intent_map' => ['commercial', 'navigational', 'transactional'],
                    'exclude_negative' => true,
                ],
            ];
        }

        public static function supportsObjectiveSplitting(): bool
        {
            return false;
        }

        public static function getIdentityBridgeCapabilities(): array
        {
            return [
                'participates_in_journeys' => false,
                'identity_keys' => [],
                'role' => 'none',
            ];
        }

        /**
         * Get the public resources exposed by this driver.
         *
         * @return array
         */
        public static function getPublicResources(): array
        {
            return ['metrics' => 'gsc_metrics'];
        }

        public static function getMetricProfiles(): array
        {
            return [
                MetricProfileTemplates::pageTotals(
                    channel: GoogleChannel::SEARCH_CONSOLE->value,
                    key: 'gsc_site_totals',
                    label: 'GSC Site Totals'
                ),
                MetricProfileTemplates::pageQueryBreakdown(
                    channel: GoogleChannel::SEARCH_CONSOLE->value,
                    key: 'gsc_site_query_breakdown',
                    label: 'GSC Site Query Breakdown'
                ),
                MetricProfileTemplates::pageGeoDeviceBreakdown(
                    channel: GoogleChannel::SEARCH_CONSOLE->value,
                    key: 'gsc_site_geo_device_breakdown',
                    label: 'GSC Site Country Device Breakdown'
                ),
                [
                    'key'           => 'gsc_site_full_breakdown',
                    'channel'       => GoogleChannel::SEARCH_CONSOLE->value,
                    'label'         => 'GSC Site Full Breakdown (Query, Geo, Device)',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'page', 'query', 'country', 'device', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['page', 'query', 'country', 'device', 'name', 'period'],
                        'groupable_fields' => ['query', 'country', 'device'],
                        'index_hints'      => [
                            ['channel', 'name', 'period', 'page', 'query', 'country', 'device'],
                        ],
                    ],
                ],
            ];
        }

        public static function getAggregationProfiles(): array
        {
            return [
                AggregationProfileTemplates::searchCubeProfile(
                    channel: GoogleChannel::SEARCH_CONSOLE->value,
                    key: 'gsc_search_cube',
                    label: 'GSC Search Cube (Standard)',
                    overrides: [
                        'asset_type'         => 'page',
                        'default_filters'    => [
                            'dimensions.searchAppearance' => 'standard',
                            'dimensions.search_type' => 'web',
                            'dimensions.search_scope' => 'overall',
                        ],
                        'group_patterns'     => [
                            ['dimensions.search_type'],
                            ['dimensions.search_type', 'daily'],
                            ['dimensions.search_scope'],
                            ['dimensions.search_scope', 'daily'],
                            ['dimensions.search_type', 'dimensions.search_scope'],
                            ['dimensions.search_type', 'dimensions.search_scope', 'daily'],
                            ['dimensions.search_scope', 'dimensions.page'],
                            ['dimensions.search_scope', 'dimensions.country'],
                            ['dimensions.search_scope', 'dimensions.device'],
                            ['dimensions.country'],
                            ['dimensions.device'],
                            ['dimensions.country', 'dimensions.device'],
                            ['dimensions.query'],
                            ['dimensions.query', 'dimensions.intent'],
                            ['dimensions.page'],
                            ['dimensions.searchAppearance'],
                            ['query'],
                            ['query', 'dimensions.intent'],
                            ['dimensions.intent'],
                            ['page'],
                            ['daily'],
                            ['daily', 'query'],
                            ['daily', 'page'],
                            ['daily', 'country'],
                            ['daily', 'device'],
                            [],
                        ],
                        'filter_contract'    => [
                            'dimensions.search_type'      => ['eq', 'neq', 'in'],
                            'dimensions.search_scope'     => ['eq', 'neq', 'in'],
                            'channel'                     => ['eq'],
                            'dimensions.country'          => ['eq', 'neq', 'in'],
                            'dimensions.device'           => ['eq', 'neq', 'in'],
                            'dimensions.query'            => ['eq', 'neq', 'in', 'like'],
                            'dimensions.intent'           => ['eq', 'neq', 'in'],
                            'dimensions.brand_relation'   => ['eq', 'neq', 'in'],
                            'dimensions.business_relevance' => ['eq', 'neq', 'in'],
                            'dimensions.page'             => ['eq', 'neq', 'in'],
                            'dimensions.searchAppearance' => ['eq', 'neq', 'in'],
                            'query'                       => ['eq', 'neq', 'in', 'like'],
                            'page'                        => ['eq', 'neq', 'in'],
                        ],
                        'reducer_strategies' => [
                            '*'        => 'sum',
                            'position' => 'weighted_by_metric',
                        ],
                    ]
                ),
                AggregationProfileTemplates::searchCubeProfile(
                    channel: GoogleChannel::SEARCH_CONSOLE->value,
                    key: 'gsc_search_cube_by_appearance',
                    label: 'GSC Search Cube by Appearance',
                    overrides: [
                        'asset_type'         => 'page',
                        'default_filters'    => [
                            'dimensions.searchAppearance' => ['operator' => 'neq', 'value' => 'standard'],
                            'dimensions.search_type' => 'web',
                            'dimensions.search_scope' => 'overall',
                        ],
                        'group_patterns'     => [
                            ['dimensions.searchAppearance'],
                            ['dimensions.searchAppearance', 'daily'],
                            ['dimensions.searchAppearance', 'dimensions.country'],
                            ['dimensions.searchAppearance', 'dimensions.device'],
                        ],
                        'filter_contract'    => [
                            'channel'                     => ['eq'],
                            'dimensions.searchAppearance' => ['eq', 'neq', 'in'],
                            'dimensions.search_type'      => ['eq', 'neq', 'in'],
                            'dimensions.search_scope'     => ['eq', 'neq', 'in'],
                            'dimensions.country'          => ['eq', 'neq', 'in'],
                            'dimensions.device'           => ['eq', 'neq', 'in'],
                        ],
                        'reducer_strategies' => [
                            '*'        => 'sum',
                            'position' => 'weighted_by_metric',
                        ],
                    ]
                ),

                AggregationProfileTemplates::organicPageFlowProfile(
                    channel: GoogleChannel::SEARCH_CONSOLE->value,
                    key: 'gsc_page_flow',
                    label: 'GSC Page Flow',
                    overrides: [
                        'default_filters' => [
                            'dimensions.search_type' => 'web',
                            'dimensions.search_scope' => 'overall',
                        ],
                        'filter_contract'    => [
                            'channel'                     => ['='],
                            'dimensions.search_type'      => ['eq', 'neq', 'in'],
                            'dimensions.search_scope'     => ['eq', 'neq', 'in'],
                            'page'                        => ['=', 'in'],
                            'dimensions.searchAppearance' => ['=', 'in'],
                            'metricDate'                  => ['between', '>=', '<='],
                        ],
                        'reducer_strategies' => [
                            '*'        => 'sum',
                            'position' => 'weighted_by_metric',
                        ],
                    ]
                ),
            ];
        }

        public static function getCanonicalMetricDictionary(): array
        {
            return [
                'clicks'          => ['clicks', 'clicks_daily'],
                'impressions'     => ['impressions', 'impressions_daily'],
                'ctr'             => ['ctr'],
                'position'        => ['position', 'position_daily'],
                'conversions'     => ['conversions', 'conversions_daily'],
                'conversion_rate' => ['conversion_rate'],
            ];
        }

        public static function getPlatformEntityIdField(): string
        {
            return 'platform_id';
        }

        public static function getChannelLabel(): string
        {
            return 'Google Search Console';
        }

        /**
         * Get the display icon for the channel.
         *
         * @return string
         */

        public static function getChannelIcon(): string
        {
            return 'G';
        }

        /**
         * Get the routes served by this driver.
         *
         * @return array
         */
        public static function getRoutes(): array
        {
            return array_merge(AssetRoutes::get(), [
                '/google-login'      => [
                    'httpMethod' => 'GET',
                    'callable'   => fn(...$args) => (new GoogleAuthController())->login(),
                    'public'     => true,
                    'admin'      => false,
                    'html'       => true
                ],
                '/google-auth-start' => [
                    'httpMethod' => 'GET',
                    'callable'   => fn(...$args) => (new GoogleAuthController())->start(),
                    'public'     => true,
                    'admin'      => false
                ],
                '/google-callback'   => [
                    'httpMethod' => 'GET',
                    'callable'   => fn(...$args) => (new GoogleAuthController())->callback($args['request'] ?? Request::createFromGlobals()),
                    'public'     => true,
                    'admin'      => false,
                    'html'       => true
                ],
                '/gsc-reports'       => [
                    'httpMethod' => 'GET',
                    'callable'   => fn(...$args) => (new ReportController())->index($args),
                    'public'     => true,
                    'admin'      => false,
                    'html'       => true
                ]
            ]);
        }

        /**
         * Get the routes that should be whitelisted from rate limiting.
         *
         * @return array
         */
        public static function getRateLimitWhitelist(): array
        {
            return [
                '/gsc-reports',
            ];
        }

        /**
         * @inheritdoc
         * @throws Exception|GuzzleException
         */
        public function fetchAvailableAssets(bool $throwOnError = false): array
        {
            if (!$this->authProvider || !$this->authProvider->hasCredentials()) {
                return [];
            }

            try {
                $api = $this->getApi();
                $sitesResponse = $api->getSites();
                $assets = ['sites' => []];

                if (isset($sitesResponse['siteEntry'])) {
                    foreach ($sitesResponse['siteEntry'] as $entry) {
                        $url = $entry['siteUrl'];
                        $assets['sites'][] = [
                            'url'             => $url,
                            'title'           => $this->deriveTitleFromUrl($url),
                            'hostname'        => $this->deriveHostnameFromUrl($url),
                            'permissionLevel' => $entry['permissionLevel'] ?? 'siteRestrictedUser',
                            'data'            => $entry
                        ];
                    }
                }

                return $assets;
            } catch (Exception $e) {
                if ($this->isAuthenticationError($e)) {
                    $this->logger?->critical("SearchConsoleDriver: Authentication failed (invalid_grant/expired). Please re-authenticate via UI.");
                } else {
                    $this->logger?->error("SearchConsoleDriver: Error fetching available assets: ".$e->getMessage());
                }

                if ($throwOnError) {
                    throw $e;
                }

                return [];
            }
        }

        /**
         * Derive a human-readable title from a GSC site URL.
         */
        public function deriveTitleFromUrl(string $url): string
        {
            return str_replace(['https://', 'http://', 'sc-domain:'], '', rtrim($url, '/'));
        }

        /**
         * Derive a hostname from a GSC site URL.
         */
        public function deriveHostnameFromUrl(string $url): string
        {
            return parse_url(str_replace('sc-domain:', 'https://', $url), PHP_URL_HOST) ?? $url;
        }

        /**
         * @inheritdoc
         */
        public function updateConfiguration(array $newData, array $currentConfig): array
        {
            $selectedSites = $newData['assets']['gsc'] ?? [];
            $enabled = $newData['enabled'] ?? false;
            $historyRange = $newData['cache_history_range'] ?? null;
            $featureToggles = $newData['feature_toggles'] ?? [];

            if (!isset($currentConfig['channels'][GoogleChannel::SEARCH_CONSOLE->value])) {
                $currentConfig['channels'][GoogleChannel::SEARCH_CONSOLE->value] = [];
            }

            $chanCfg = &$currentConfig['channels'][GoogleChannel::SEARCH_CONSOLE->value];

            if (array_key_exists('search_types', $newData)) {
                if (!is_array($newData['search_types']) || !$newData['search_types'] || array_diff($newData['search_types'], self::SEARCH_TYPES)) {
                    throw new \InvalidArgumentException('search_types must contain supported GSC types.');
                }
                $chanCfg['search_types'] = array_values(array_unique($newData['search_types']));
            }

            if (array_key_exists('search_scopes', $newData)) {
                if (!is_array($newData['search_scopes']) || !$newData['search_scopes']) {
                    throw new \InvalidArgumentException('search_scopes must be a non-empty list of supported GSC scopes.');
                }
                $normalizedScopes = array_map([self::class, 'normalizeSearchScope'], $newData['search_scopes']);
                $chanCfg['search_scopes'] = array_values(array_unique($normalizedScopes));
            }

            if ($historyRange) {
                $chanCfg['cache_history_range'] = $historyRange;
            }

            // Cron settings
            foreach (GoogleFeature::cron() as $feature) {
                $key = $feature->value;
                if (isset($featureToggles[$key])) {
                    $chanCfg[$key] = (int)$featureToggles[$key];
                }
            }

            $chanCfg['enabled'] = $enabled;
            if (isset($newData['granular_sync'])) {
                $chanCfg['granular_sync'] = filter_var($newData['granular_sync'], FILTER_VALIDATE_BOOLEAN);
            }
            if (isset($newData['max_workers'])) {
                $chanCfg['max_workers'] = (int)$newData['max_workers'];
            }

            // Synthetic generation toggle
            if (isset($featureToggles['calculate_synthetics'])) {
                $chanCfg['calculate_synthetics'] = filter_var($featureToggles['calculate_synthetics'], FILTER_VALIDATE_BOOLEAN);
            }

            // Redis cache toggle
            if (isset($featureToggles['cache_aggregations'])) {
                $prevValue = (bool)($chanCfg['cache_aggregations'] ?? false);
                $newValue = (bool)$featureToggles['cache_aggregations'];
                $chanCfg['cache_aggregations'] = $newValue;

                if ($prevValue && !$newValue && class_exists('\Anibalealvarezs\ApiDriverCore\Services\CacheStrategyService')) {
                    CacheStrategyService::clearChannel(GoogleChannel::SEARCH_CONSOLE->value);
                }
            }

            if (empty($selectedSites) && isset($newData['type']) && $newData['type'] !== 'global') {
                if ($this->logger) {
                    $this->logger->warning("Received empty sites payload for Google Search Console, skipping update to prevent wipe.");
                }

                return $currentConfig;
            }

            // Sites management
            $currentSites = $chanCfg['sites'] ?? [];

            $newSitesList = [];
            $selectedMap = [];
            foreach ($selectedSites as $sel) {
                $normUrl = FieldsNormalizerHelper::getCleanString($sel['url']);
                $selectedMap[$normUrl] = $sel;
            }

            $processedNormUrls = [];
            foreach ($currentSites as $site) {
                $normUrl = FieldsNormalizerHelper::getCleanString($site['url']);
                if (isset($selectedMap[$normUrl])) {
                    $site['enabled'] = filter_var($selectedMap[$normUrl]['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
                    $site['target_countries'] = $selectedMap[$normUrl]['target_countries'] ?? [];
                    $site['target_keywords'] = $selectedMap[$normUrl]['target_keywords'] ?? [];
                    $site['lost_access'] = filter_var($selectedMap[$normUrl]['lost_access'] ?? false, FILTER_VALIDATE_BOOLEAN);
                    $site['data'] = $selectedMap[$normUrl]['data'] ?? $site['data'] ?? [];
                    if (($site['data']['permissionLevel'] ?? null) === 'siteUnverifiedUser') {
                        $site['enabled'] = false;
                    }
                    $newSitesList[] = $site;
                    $processedNormUrls[] = $normUrl;
                }
            }

            foreach ($selectedSites as $sel) {
                $normUrl = FieldsNormalizerHelper::getCleanString($sel['url']);
                if (!in_array($normUrl, $processedNormUrls)) {
                    $siteData = $sel['data'] ?? [];
                    $newSitesList[] = [
                        'url'              => $sel['url'],
                        'title'            => $this->deriveTitleFromUrl($sel['url']),
                        'hostname'         => $this->deriveHostnameFromUrl($sel['url']),
                        'enabled'          => filter_var($sel['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN) && (($siteData['permissionLevel'] ?? null) !== 'siteUnverifiedUser'),
                        'target_countries' => $sel['target_countries'] ?? [],
                        'target_keywords'  => $sel['target_keywords'] ?? [],
                        'lost_access'      => filter_var($sel['lost_access'] ?? false, FILTER_VALIDATE_BOOLEAN),
                        'data'             => $siteData
                    ];
                }
            }

            $chanCfg['sites'] = $newSitesList;

            return $currentConfig;
        }

        /**
         * @inheritdoc
         */
        public function validateAuthentication(): array
        {
            if (!$this->authProvider || !$this->authProvider->hasCredentials()) {
                return [
                    'success' => false,
                    'message' => 'Credentials not configured. Please complete Google login to acquire a token.',
                    'details' => []
                ];
            }

            try {
                $api = $this->getApi();
                $api->getSites();

                return [
                    'success' => true,
                    'message' => 'Authentication is valid.',
                    'details' => []
                ];
            } catch (Exception|GuzzleException $e) {
                return [
                    'success' => false,
                    'message' => $e->getMessage(),
                    'details' => []
                ];
            }
        }

        public function getChannel(): string
        {
            return GoogleChannel::SEARCH_CONSOLE->value;
        }

        /**
         * @throws Exception
         */
        public function sync(
            DateTime  $startDate,
            DateTime  $endDate,
            array     $config = [],
            ?callable $shouldContinue = null,
            ?callable $identityMapper = null
        ): Response
        {
            if (!$this->authProvider) {
                throw new Exception("AuthProvider not set for SearchConsoleDriver");
            }

            if (!$this->dataProcessor) {
                throw new Exception("DataProcessor not set for SearchConsoleDriver");
            }

            try {
                $api = $this->initializeApi($config);
                $totalStats = ['metrics' => 0, 'rows' => 0, 'duplicates' => 0];

                $chanCfg = $config[GoogleChannel::SEARCH_CONSOLE->value] ?? [];
                $sitesToProcess = $config['sites'] ?? $chanCfg['sites'] ?? [];
                $rowLimit = $config['row_limit'] ?? $chanCfg['row_limit'] ?? 25000;
                $calculateSynthetics = filter_var($config['calculate_synthetics'] ?? $chanCfg['calculate_synthetics'] ?? true, FILTER_VALIDATE_BOOLEAN);
                $searchTypes = $config['search_types'] ?? $chanCfg['search_types'] ?? self::DEFAULT_SEARCH_TYPES;
                if (!is_array($searchTypes) || !$searchTypes || array_diff($searchTypes, self::SEARCH_TYPES)) {
                    throw new \InvalidArgumentException('search_types must be a non-empty list of supported GSC types.');
                }
                $searchScopes = $config['search_scopes'] ?? $chanCfg['search_scopes'] ?? self::DEFAULT_SEARCH_SCOPES;
                if (!is_array($searchScopes) || !$searchScopes) {
                    throw new \InvalidArgumentException('search_scopes must be a non-empty list of supported GSC scopes.');
                }
                $searchScopes = array_values(array_unique(array_map([self::class, 'normalizeSearchScope'], $searchScopes)));

                // 1. Batch Resolve Identities via Oracle
                $pageMap = [];
                $caMap = [];
                $accountMap = [];
                $targetAccountId = $config['account_id'] ?? null;
                if ($identityMapper && !empty($sitesToProcess)) {
                    $urls = [];
                    $caPlatformIds = [];
                    foreach ($sitesToProcess as $site) {
                        $siteUrl = (string)($site['url'] ?? $site);

                        // Resolve configuration enabled status
                        $siteEnabled = true;
                        if (is_array($site)) {
                            $siteEnabled = (bool)($site['enabled'] ?? true);
                        } else {
                            $configSites = $config['sites'] ?? $chanCfg['sites'] ?? [];
                            foreach ($configSites as $cSite) {
                                if (is_array($cSite) && ($cSite['url'] ?? null) === $siteUrl) {
                                    $siteEnabled = (bool)($cSite['enabled'] ?? true);
                                    break;
                                }
                            }
                        }
                        if (!$siteEnabled) {
                            continue;
                        }

                        // Use the formal platform ID calculation (same as Scheduler)
                        $pId = self::getPlatformId(['url' => $siteUrl], AssetCategory::IDENTITY, 'gsc');
                        $cleanTargetId = $targetAccountId ? ltrim($targetAccountId, '#') : null;
                        if ($cleanTargetId) {
                            $cleanTargetId = self::getPlatformId(['url' => $cleanTargetId], AssetCategory::IDENTITY, 'gsc');
                        }
                        if ($cleanTargetId && $cleanTargetId !== $pId) {
                            continue;
                        }
                        $urls[] = $siteUrl;
                        $caPlatformIds[] = $pId;
                    }
                    $pageMap = $identityMapper('pages', ['urls' => $urls]) ?? [];
                    $caMap = $identityMapper('channeled_accounts', ['platform_ids' => $caPlatformIds]) ?? [];
                    $accountMap = $identityMapper('accounts', ['names' => ['Google Search Console', 'Google', 'google']]) ?? [];
                }

                $startDateCarbon = Carbon::instance($startDate);
                $endDateCarbon = Carbon::instance($endDate);

                $targetAccountId = $config['account_id'] ?? null;

                foreach ($sitesToProcess as $site) {
                    $siteUrl = (string)($site['url'] ?? $site);

                    // Resolve configuration enabled status
                    $siteEnabled = true;
                    if (is_array($site)) {
                        $siteEnabled = (bool)($site['enabled'] ?? true);
                    } else {
                        $configSites = $config['sites'] ?? $chanCfg['sites'] ?? [];
                        foreach ($configSites as $cSite) {
                            if (is_array($cSite) && ($cSite['url'] ?? null) === $siteUrl) {
                                $siteEnabled = (bool)($cSite['enabled'] ?? true);
                                break;
                            }
                        }
                    }

                    if (!$siteEnabled) {
                        continue;
                    }

                    // Use the formal platform ID calculation (same as Scheduler)
                    $currentPlatformId = self::getPlatformId(['url' => $siteUrl], AssetCategory::IDENTITY, 'gsc');
                    $cleanTargetId = $targetAccountId ? ltrim($targetAccountId, '#') : null;
                    if ($cleanTargetId) {
                        $cleanTargetId = self::getPlatformId(['url' => $cleanTargetId], AssetCategory::IDENTITY, 'gsc');
                    }
                    if ($cleanTargetId && $cleanTargetId !== $currentPlatformId) {
                        continue;
                    }

                    $caPlatformId = self::getPlatformId(['url' => $siteUrl], AssetCategory::IDENTITY, 'gsc');
                    $ca = $caMap[$caPlatformId] ?? null;
                    if ($ca && method_exists($ca, 'isEnabled') && !$ca->isEnabled()) {
                        continue;
                    }

                    $pLevel = $site['permissionLevel'] ?? null;
                    if (in_array($pLevel, ['siteRestrictedUser', 'siteUnverifiedUser'])) {
                        $this->logger?->warning("--- SKIP: Permission insufficient for $siteUrl ($pLevel)");
                        continue;
                    }

                    $caPlatformId = self::getPlatformId(['url' => $siteUrl], AssetCategory::IDENTITY, 'gsc');
                    $ca = $caMap[$caPlatformId] ?? null;
                    $page = $pageMap[$caPlatformId] ?? null;
                    if (!is_object($page)) {
                        $page = (new UniversalEntity())->setPlatformId($caPlatformId);
                    }
                    $siteKey = is_object($page) ? ($page->getCanonicalId() ?? $page->getPlatformId() ?? $siteUrl) : $siteUrl;

                    // CHUNKING: Process in 7-day windows to balance Privacy Thresholds vs Memory/DB performance
                    $chunkStart = clone $startDateCarbon;
                    while ($chunkStart <= $endDateCarbon) {
                        $chunkEnd = (clone $chunkStart)->addDays(6);
                        if ($chunkEnd > $endDateCarbon) $chunkEnd = clone $endDateCarbon;

                        $chunkStartStr = $chunkStart->format('Y-m-d');
                        $chunkEndStr = $chunkEnd->format('Y-m-d');

                        if ($shouldContinue && !$shouldContinue()) {
                            throw new Exception("Sync aborted by the orchestrator.");
                        }

                        $this->logger?->info(">>> INICIO: Sincronizando GSC para Sitio: $siteUrl (Ventana: $chunkStartStr a $chunkEndStr)");

                        try {
                            // FETCH IN BULK FOR THE CHUNK
                            $rows = $this->fetchGSCPeriodData(
                                api: $api,
                                siteUrl: $siteUrl,
                                startDate: $chunkStartStr,
                                endDate: $chunkEndStr,
                                rowLimit: $rowLimit,
                                calculateSynthetics: $calculateSynthetics,
                                shouldContinue: $shouldContinue,
                                searchTypes: array_values(array_unique($searchTypes)),
                                searchScopes: $searchScopes
                            );

                            if (empty($rows)) {
                                $this->logger?->info("--- INFO: No se encontraron datos GSC para Sitio: $siteUrl ($chunkStartStr a $chunkEndStr)");
                                $chunkStart->addDays(7);
                                continue;
                            }

                            $mainAccount = $accountMap['Google Search Console'] ?? $accountMap['Google'] ?? $accountMap['google'] ?? ($config['accounts_group_name'] ?? 'Default');
                            $caObject = is_object($ca) ? $ca : (new UniversalEntity())->setPlatformId($caPlatformId);
                            $accObject = (is_object($caObject) && method_exists($caObject, 'getAccount')) ? $caObject->getAccount() : (method_exists($caObject, 'getContext') ? ($caObject->getContext()['account'] ?? $mainAccount) : $mainAccount);

                            $collection = GoogleSearchConsoleConvert::metrics(
                                rows: $rows,
                                siteUrl: $siteUrl,
                                siteKey: $siteKey,
                                logger: $this->logger,
                                page: $page,
                                channeledAccount: $caObject,
                                account: $accObject
                            );

                            if ($this->dataProcessor && $collection->count() > 0) {
                                $this->validateHierarchicalIntegrity(collection: $collection, type: HierarchyType::PAGE);

                                $result = ($this->dataProcessor)($collection, $this->logger);

                                $totalStats['metrics'] += $result['metrics'] ?? 0;
                                $totalStats['rows'] += count($rows);
                                $totalStats['duplicates'] += $result['duplicates'] ?? 0;

                                $this->logger?->info("+++ ÉXITO: Sincronizados ".count($rows)." registros GSC para $siteUrl");
                            }
                        } catch (Exception $e) {
                            $this->logger?->error("!!! ERROR: Fallo al sincronizar ventana $chunkStartStr a $chunkEndStr para $siteUrl: ".$e->getMessage());
                            if (str_contains($e->getMessage(), 'Sync aborted')) throw $e;
                            if ($this->isAuthenticationError($e)) throw $e;
                            // A partially fetched type/window must remain retryable by the scheduler.
                            throw $e;
                        }

                        $chunkStart->addDays(7);
                    }
                }

                return new Response(json_encode([
                    'status'  => 'success',
                    'message' => 'Search Console sync completed',
                    'stats'   => $totalStats
                ]));

            } catch (Exception $e) {
                if ($this->isAuthenticationError($e)) {
                    $this->logger?->critical("!!!! ERROR CRÍTICO DE AUTENTICACIÓN: SearchConsoleDriver falló debido a un token inválido o expirado: ".$e->getMessage());

                    return new Response(json_encode([
                        'status'     => 'error',
                        'message'    => 'Authentication failed. Please re-authenticate.',
                        'error_code' => 'auth_failure'
                    ]), 401);
                }

                $this->logger?->critical("!!!! ERROR CRÍTICO: SearchConsoleDriver falló: ".$e->getMessage());
                throw $e;
            }
        }

        /**
         * @throws GuzzleException
         */
        protected function fetchGSCPeriodData(
            object    $api,
            string    $siteUrl,
            string    $startDate,
            string    $endDate,
            int       $rowLimit = 25000,
            bool      $calculateSynthetics = true,
            ?callable $shouldContinue = null,
            array     $searchTypes = self::DEFAULT_SEARCH_TYPES,
            array     $searchScopes = ['overall']
        ): array
        {
            $finalRows = [];
            $current = Carbon::parse($startDate);
            $end = Carbon::parse($endDate);

            while ($current <= $end) {
                if ($shouldContinue && !$shouldContinue()) {
                    throw new Exception("Sync aborted by the orchestrator.");
                }
                $dayStr = $current->format('Y-m-d');
                $this->logger?->info(">>> Fetching GSC Data for Date: $dayStr");

                foreach ($searchTypes as $searchType) {
                    foreach ($searchScopes as $searchScope) {
                        if ($shouldContinue && !$shouldContinue()) throw new Exception('Sync aborted by the orchestrator.');
                        $dayRows = $this->fetchGSCDailyData($api, $siteUrl, $dayStr, $rowLimit, $calculateSynthetics, $searchType, $shouldContinue, $searchScope);
                        $finalRows = array_merge($finalRows, $dayRows);
                    }
                }

                $current->addDay();
            }

            return $finalRows;
        }

        /**
         * Fetches and reconciles all GSC data for a single day using the Power Set of dimensions.
         */
        protected function fetchGSCDailyData(
            object $api,
            string $siteUrl,
            string $date,
            int    $rowLimit = 25000,
            bool   $calculateSynthetics = true,
            string $searchType = 'web',
            ?callable $shouldContinue = null,
            string $searchScope = 'overall'
        ): array
        {
            if (!in_array($searchType, self::SEARCH_TYPES, true)) throw new \InvalidArgumentException('Unsupported GSC search type.');
            $searchScope = self::normalizeSearchScope($searchScope);
            $apiScope = self::apiScopeValue($searchScope);

            if ($searchScope === 'generative_ai') {
                if ($date < self::GENERATIVE_AI_START_DATE || !in_array($searchType, self::GENERATIVE_AI_SUPPORTED_TYPES, true)) {
                    return [];
                }
                if ($searchType === 'discover') {
                    $rows = $this->fetchWithRetry($api, $siteUrl, $date, $date, ['date', 'page', 'country'], $rowLimit, $searchType, $shouldContinue, $apiScope);
                    return array_map(static function (array $row) use ($date, $searchType, $siteUrl): array {
                        return [
                            'date' => $row['keys'][0] ?? $date,
                            'page' => $row['keys'][1] ?? $siteUrl,
                            'country' => strtoupper($row['keys'][2] ?? Helpers::$defaultValues['country']),
                            'search_type' => $searchType, 'search_scope' => 'generative_ai', 'searchAppearance' => 'standard',
                            'clicks' => $row['clicks'], 'impressions' => $row['impressions'],
                            'ctr' => $row['ctr'], 'synthetic' => false,
                        ];
                    }, $rows);
                }

                // Generative AI scope for web / webMultimodal supports [date, country, page, device] only (no query, no position, no searchAppearance).
                $baseDimensions = ['country', 'page', 'device'];
                $reconcileDimensions = ['date', 'country', 'page', 'device'];
                $subsetsToFetch = [[]];
                if ($calculateSynthetics) {
                    $numDims = count($baseDimensions);
                    for ($i = 1; $i < (1 << $numDims); $i++) {
                        $subset = [];
                        for ($j = 0; $j < $numDims; $j++) {
                            if ($i & (1 << $j)) {
                                $subset[] = $baseDimensions[$j];
                            }
                        }
                        $subsetsToFetch[] = $subset;
                    }
                } else {
                    $subsetsToFetch = [$baseDimensions];
                }

                $dayRows = [];
                foreach ($subsetsToFetch as $dimSubset) {
                    $actualDims = array_merge(['date'], $dimSubset);
                    $rows = $this->fetchWithRetry($api, $siteUrl, $date, $date, $actualDims, $rowLimit, $searchType, $shouldContinue, $apiScope);
                    if ($calculateSynthetics && !$dimSubset && !$rows) return [];
                    foreach ($rows as $row) {
                        $dayRows[] = array_merge($row, ['subset' => $actualDims]);
                    }
                }

                if (empty($dayRows)) return [];

                Helpers::$defaultValues['page'] = $siteUrl;
                $reconciledRows = Helpers::getFinalRecords(
                    $dayRows,
                    [],
                    $calculateSynthetics ? ['country'] : [],
                    $reconcileDimensions,
                    0.001,
                    200,
                    $this->logger
                );

                return array_map(static function (array $row) use ($searchType): array {
                    unset($row['position'], $row['query']);
                    $row['searchAppearance'] = 'standard';
                    $row['search_type'] = $searchType;
                    $row['search_scope'] = 'generative_ai';

                    return $row;
                }, $reconciledRows);
            }

            if (in_array($searchType, ['discover', 'googleNews'], true)) {
                // These feeds have neither search queries nor ranking positions.
                $rows = $this->fetchWithRetry($api, $siteUrl, $date, $date, ['date', 'page', 'country'], $rowLimit, $searchType, $shouldContinue);
                return array_map(static function (array $row) use ($date, $searchType, $siteUrl): array {
                    return [
                        'date' => $row['keys'][0] ?? $date,
                        'page' => $row['keys'][1] ?? $siteUrl,
                        'country' => strtoupper($row['keys'][2] ?? Helpers::$defaultValues['country']),
                        'search_type' => $searchType, 'search_scope' => 'overall', 'searchAppearance' => 'standard',
                        'clicks' => $row['clicks'], 'impressions' => $row['impressions'],
                        'ctr' => $row['ctr'], 'synthetic' => false,
                    ];
                }, $rows);
            }
            $baseDimensions = ['query', 'country', 'page', 'device'];
            $reconcileDimensions = ['date', 'query', 'country', 'page', 'device'];

            // 1. Generate Power Set of dimensions (2^4 = 16 combinations)
            // This ensures we capture EVERY level of knowledge provided by Google.
            $subsetsToFetch = [[]]; // Start with S0: [date]
            if ($calculateSynthetics) {
                $numDims = count($baseDimensions);
                for ($i = 1; $i < (1 << $numDims); $i++) {
                    $subset = [];
                    for ($j = 0; $j < $numDims; $j++) {
                        if ($i & (1 << $j)) {
                            $subset[] = $baseDimensions[$j];
                        }
                    }
                    $subsetsToFetch[] = $subset;
                }
            } else {
                $subsetsToFetch = [$baseDimensions];
            }

            // 2. Fetch all combinations for this specific day
            $dayRows = [];
            foreach ($subsetsToFetch as $dimSubset) {
                $actualDims = array_merge(['date'], $dimSubset);
                $rows = $this->fetchWithRetry($api, $siteUrl, $date, $date, $actualDims, $rowLimit, $searchType, $shouldContinue);
                if ($calculateSynthetics && !$dimSubset && !$rows) return [];
                $this->logger?->info("GSC Subset [".implode(',', $actualDims)."]: ".count($rows)." rows fetched.");
                foreach ($rows as $row) {
                    $dayRows[] = array_merge($row, ['subset' => $actualDims]);
                }
            }

            if (empty($dayRows)) return [];

            // 3. Perform Möbius Reconciliation (Daily Truth)
            // This will calculate residuals for each level of the power set.
            Helpers::$defaultValues['page'] = $siteUrl;
            $reconciledRows = Helpers::getFinalRecords(
                $dayRows,
                $calculateSynthetics ? ['query'] : [],
                $calculateSynthetics ? ['country'] : [],
                $reconcileDimensions,
                0.001,
                200,
                $this->logger
            );
            $this->logger?->info("GSC Reconciliation complete: ".count($dayRows)." input rows -> ".count($reconciledRows)." reconciled rows.");

            // 4. Final normalization and add Search Appearance (Standard)
            // We tag all reconciled rows as 'standard' so they can be filtered separately from specific appearance breakdowns.
            $finalDayRows = array_map(function ($row) use ($searchType) {
                $row['searchAppearance'] = 'standard';
                $row['search_type'] = $searchType;
                $row['search_scope'] = 'overall';

                return $row;
            }, $reconciledRows);

            // Pass 2: Search Appearance (Parallel Set - Not processed by Möbius/IPF)
            $appearanceRows = $this->fetchWithRetry($api, $siteUrl, $date, $date, ['searchAppearance'], $rowLimit, $searchType, $shouldContinue);
            foreach ($appearanceRows as $row) {
                $finalDayRows[] = [
                    'date'             => $date,
                    'query'            => Helpers::$defaultValues['query'],
                    'country'          => strtoupper(Helpers::$defaultValues['country']),
                    'device'           => strtolower(Helpers::$defaultValues['device']),
                    'page'             => Helpers::$defaultValues['page'] ?? $siteUrl,
                    'searchAppearance' => $row['keys'][0] ?? 'standard',
                    'search_type'      => $searchType,
                    'search_scope'     => 'overall',
                    'clicks'           => $row['clicks'],
                    'impressions'      => $row['impressions'],
                    'ctr'              => $row['ctr'],
                    'position'         => $row['position'],
                    'synthetic'        => false
                ];
            }

            return $finalDayRows;
        }

        /**
         * @throws GuzzleException
         */
        private function fetchWithRetry(SearchConsoleApi $api, string $siteUrl, string $startDate, string $endDate, array $dimensions, int $rowLimit, string $searchType = 'web', ?callable $shouldContinue = null, ?string $scope = null): array
        {
            $maxRetries = 3;
            $retryCount = 0;
            while ($retryCount < $maxRetries) {
                if ($shouldContinue && !$shouldContinue()) throw new Exception('Sync aborted by the orchestrator.');
                try {
                    if ($scope !== null) {
                        $response = $api->getAllSearchQueryResults(
                            siteUrl: $siteUrl,
                            startDate: $startDate,
                            endDate: $endDate,
                            rowLimit: $rowLimit,
                            dimensions: $dimensions,
                            type: $searchType,
                            scope: $scope
                        );
                    } else {
                        $response = $api->getAllSearchQueryResults(
                            siteUrl: $siteUrl,
                            startDate: $startDate,
                            endDate: $endDate,
                            rowLimit: $rowLimit,
                            dimensions: $dimensions,
                            type: $searchType
                        );
                    }

                    return $response['rows'] ?? [];
                } catch (Exception $e) {
                    $retryCount++;
                    if ($retryCount >= $maxRetries) throw $e;
                    usleep(500000 * $retryCount);
                } catch (GuzzleException $e) {
                    $retryCount++;
                    if ($retryCount >= $maxRetries) throw $e;
                }
            }

            return [];
        }

        private function getAllSubsets(array $input): array
        {
            $result = [[]];
            foreach ($input as $element) {
                foreach ($result as $combination) {
                    $result[] = array_merge($combination, [$element]);
                }
            }

            return $result;
        }

        /**
         * @inheritdoc
         */
        public function getConfigSchema(): array
        {
            return [
                'global'  => [
                    'enabled'              => false,
                    'cache_history_range'  => '16 months',
                    'cache_aggregations'   => true,
                    'calculate_synthetics' => true,
                    'search_types'         => self::DEFAULT_SEARCH_TYPES,
                    'search_scopes'        => self::DEFAULT_SEARCH_SCOPES,
                    'cron_recent_hour'     => 5,
                    'cron_recent_minute'   => 0,
                ],
                'entity'  => [
                    'url'               => '',
                    'title'             => '',
                    'hostname'          => '',
                    'enabled'           => true,
                    'target_countries'  => [],
                    'target_keywords'   => [],
                    'include_keywords'  => [],
                    'exclude_keywords'  => [],
                    'include_countries' => [],
                    'exclude_countries' => [],
                    'include_pages'     => [],
                    'exclude_pages'     => [],
                    'lost_access'       => false,
                ],
                'metrics' => [
                    'clicks'      => ['enabled' => true, 'format' => 'number', 'precision' => 0],
                    'impressions' => ['enabled' => true, 'format' => 'number', 'precision' => 0],
                    'ctr'         => ['enabled' => true, 'format' => 'percent', 'precision' => 2],
                    'position'    => ['enabled' => true, 'format' => 'number', 'precision' => 1, 'sparkline_direction' => 'inverted'],
                ]
            ];
        }

        /**
         * @inheritdoc
         */
        public function seedDemoData(SeederInterface $seeder, array $config = []): void
        {
            $output = $config['output'] ?? null;
            if ($output) $output->writeln("🔍 GSC (10 Sites, 6 Months, Correct Universal SEO Domain Model)...");

            $dates = $seeder->getDates(180);
            $countryEnumValues = ['USA', 'ESP', 'MEX', 'COL'];
            $deviceEnumValues = ['desktop', 'mobile', 'tablet'];
            // $appearances = ['AMP_TOP_STORIES', 'PRODUCT_SNIPPETS', 'REVIEW_SNIPPET', 'VIDEO', 'ORGANIC_SHOPPING'];

            $dimManager = $seeder->getDimensionManager();

            // Pre-fetch Universal Entities via Seeder
            $countries = [];
            foreach ($countryEnumValues as $code) {
                $countries[$code] = $seeder->resolveEntity('country', ['code' => $code, 'name' => $code]);
            }
            $devices = [];
            foreach ($deviceEnumValues as $type) {
                $devices[$type] = $seeder->resolveEntity('device', ['type' => $type]);
            }

            $faker = Factory::create('en_US');
            $gscChan = GoogleChannel::SEARCH_CONSOLE;

            $gscAcc = $seeder->resolveEntity('account', ['name' => 'Demo Agency GSC']);

            for ($s = 1; $s <= 10; $s++) {
                $sitePId = "https://demo-site-$s.com/";
                $site = $seeder->resolveEntity('page', [
                    'platformId'  => $sitePId,
                    'account'     => $gscAcc,
                    'title'       => "Demo Site $s",
                    'url'         => $sitePId,
                    'canonicalId' => $sitePId
                ]);

                $ca = $seeder->resolveEntity('channeled_account', [
                    'platformId' => $sitePId,
                    'account'    => $gscAcc,
                    'type'       => GoogleEntityType::SITE->value,
                    'channel'    => GoogleChannel::SEARCH_CONSOLE->value,
                    'name'       => "Demo Site $s"
                ]);

                foreach ($dates as $date) {
                    foreach ($countryEnumValues as $code) {
                        foreach ($deviceEnumValues as $type) {
                            $country = $countries[$code];
                            $device = $devices[$type];

                            $dimSet = $dimManager->resolveDimensionSet([
                                ['dimensionKey' => 'country', 'dimensionValue' => $code],
                                ['dimensionKey' => 'device', 'dimensionValue' => $type],
                                ['dimensionKey' => 'search_type', 'dimensionValue' => 'web'],
                            ]);

                            $imps = rand(10, 100);
                            $clicks = (int)($imps * rand(1, 5) / 100);

                            foreach (['impressions' => $imps, 'clicks' => $clicks] as $name => $val) {
                                if ($val <= 0) continue;
                                $seeder->queueMetric(
                                    channel: $gscChan,
                                    name: $name,
                                    date: $date,
                                    value: $val,
                                    setId: $dimSet->id,
                                    pageId: $site->id,
                                    caId: $ca->id,
                                    gAccId: $gscAcc->id,
                                    accName: $gscAcc->getTitle(),
                                    caPId: $sitePId,
                                    pageUrl: $sitePId,
                                    data: json_encode(['raw' => $val])
                                );
                            }
                        }
                    }
                }
            }
        }

        /**
         * @inheritdoc
         */
        public static function getAssetPatterns(): array
        {
            return [
                'gsc' => [
                    'category'          => [AssetCategory::IDENTITY, AssetCategory::PAGEABLE],
                    'key'               => 'sites',
                    'channeled_account' => [
                        'platform_id'             => [
                            'type' => 'md5',
                            'key'  => 'url'
                        ],
                        'platform_created_at_key' => 'created_time',
                        'name_key'                => 'title',
                        'type'                    => GoogleEntityType::SITE->value,
                        'data_key'                => 'data'
                    ],
                    'page'              => [
                        'canonical_id' => [
                            'prefix' => 'gsc:domain',
                            'field'  => 'hostname'
                        ],
                        'platform_id'  => [
                            'type' => 'md5',
                            'key'  => 'url'
                        ],
                        'title_key'    => 'title',
                        'url'          => [
                            'type' => 'default'
                        ],
                        'hostname_key' => 'hostname',
                        'data_key'     => 'data'
                    ]
                ],
            ];
        }

        public static function getPages(array $asset): array
        {
            return [
                // GSC Site
                [
                    'platformId'  => self::getPlatformId($asset, AssetCategory::PAGEABLE, 'gsc'),
                    'canonicalId' => self::getCanonicalId($asset, AssetCategory::PAGEABLE, 'gsc'),
                    'hostname'    => self::getPageHostname(asset: $asset),
                    'title'       => self::getPageTitle(asset: $asset),
                    'url'         => self::getPageUrl(asset: $asset),
                    'enabled'     => filter_var($asset['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
                    'data'        => self::getPageData(asset: $asset)
                ]
            ];
        }

        public static function getChanneledAccounts(array $asset): array
        {
            return [
                // GSC Site
                [
                    'platformId'        => self::getPlatformId($asset, AssetCategory::IDENTITY, 'gsc'),
                    'platformCreatedAt' => self::getChanneledAccountPlatformCreatedAt(asset: $asset),
                    'name'              => self::getChanneledAccountName(asset: $asset),
                    'type'              => self::getChanneledAccountType(),
                    'account'           => self::getChannelLabel(),
                    'enabled'           => filter_var($asset['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
                    'data'              => self::getChanneledAccountData(asset: $asset)
                ]
            ];
        }

        // PAGE FIELDS

        public static function getPagePlatformId(array $asset, ?string $key = null): string
        {
            return self::getPlatformId($asset, AssetCategory::PAGEABLE, 'gsc');
        }

        public static function getPageCanonicalId(array $asset, ?string $key = null): string
        {
            return 'gsc:domain:'.self::getPageHostname($asset, $key);
        }

        public static function getPageHostname(array $asset, ?string $key = null): string
        {
            $idKey = $key ?: 'hostname';

            return isset($asset[$idKey]) && $asset[$idKey] ? FieldsNormalizerHelper::getCleanString($asset[$idKey]) : '';
        }

        public static function getPageTitle(array $asset, ?string $key = null): string
        {
            $idKey = $key ?: 'title';

            return isset($asset[$idKey]) && $asset[$idKey] ? FieldsNormalizerHelper::getCleanString($asset[$idKey]) : '';
        }

        public static function getPageUrl(array $asset, ?string $key = null): string
        {
            $idKey = $key ?: 'url';

            return isset($asset[$idKey]) && $asset[$idKey] ? FieldsNormalizerHelper::getCleanString($asset[$idKey]) : '';
        }

        public static function getPageData(array $asset, ?string $key = null): array
        {
            $idKey = $key ?: 'data';

            return isset($asset[$idKey]) && $asset[$idKey] ? FieldsNormalizerHelper::getCleanArray($asset[$idKey]) : [];
        }

        public static function getPlatformId(array $asset, AssetCategory $category, string $context): string
        {
            return match ($category) {
                AssetCategory::IDENTITY, AssetCategory::PAGEABLE => self::deriveSearchConsoleId($asset),
                default => (string)($asset['id'] ?? '')
            };
        }

        public static function getCanonicalId(array $asset, AssetCategory $category, string $context): string
        {
            if ($category !== AssetCategory::PAGEABLE) {
                return self::getPlatformId($asset, $category, $context);
            }

            $patterns = self::getAssetPatterns();
            $prefix = $patterns[$context]['page']['canonical_id']['prefix'] ?? 'gsc:domain';

            $pId = self::deriveSearchConsoleHostname($asset);
            if (!$pId) return '';

            return str_starts_with($pId, $prefix.':') ? $pId : $prefix.':'.$pId;
        }

        private static function deriveSearchConsoleId(array $asset): string
        {
            $id = $asset['id'] ?? $asset['url'] ?? null;
            if ($id && (str_starts_with($id, 'http') || str_contains($id, '/') || str_starts_with($id, 'sc-domain:'))) {
                return md5(FieldsNormalizerHelper::getCleanString($id));
            }

            return $id ? (string)$id : '';
        }

        private static function deriveSearchConsoleHostname(array $asset): string
        {
            $id = $asset['hostname'] ?? $asset['url'] ?? $asset['id'] ?? null;
            if (!$id) return '';
            $id = FieldsNormalizerHelper::getCleanString($id);
            if (str_starts_with($id, 'gsc:domain:')) {
                $id = str_replace('gsc:domain:', '', $id);
            }
            if (str_starts_with($id, 'http')) {
                return parse_url($id, PHP_URL_HOST) ?: $id;
            }

            return $id;
        }

        // CHANNELED ACCOUNT FIELDS

        public static function getChanneledAccountPlatformId(array $asset, ?string $key = null): string
        {
            return self::getPlatformId($asset, AssetCategory::IDENTITY, 'gsc');
        }

        public static function getChanneledAccountPlatformCreatedAt(array $asset, ?string $key = null): string
        {
            $idKey = $key ?: 'created_time';

            return isset($asset[$idKey]) && $asset[$idKey] ? FieldsNormalizerHelper::getCleanString($asset[$idKey]) : '';
        }

        public static function getChanneledAccountName(array $asset, ?string $key = null): string
        {
            $idKey = $key ?: 'title';

            return isset($asset[$idKey]) && $asset[$idKey] ? FieldsNormalizerHelper::getCleanString($asset[$idKey]) : '';
        }

        public static function getChanneledAccountType(string|GoogleEntityType $entityType = GoogleEntityType::SITE): string
        {
            return $entityType instanceof GoogleEntityType ? $entityType->value : $entityType;
        }

        public static function getChanneledAccountData(array $asset, ?string $key = null): array
        {
            $idKey = $key ?: 'data';

            return isset($asset[$idKey]) && $asset[$idKey] ? FieldsNormalizerHelper::getCleanArray($asset[$idKey]) : [];
        }

        /**
         * @inheritdoc
         */
        public static function getPageTypes(): array
        {
            return [
                GoogleEntityType::SITE->value => 'GSC Site'
            ];
        }

        /**
         * @inheritdoc
         */
        public static function getAccountTypes(): array
        {
            return [
                GoogleEntityType::SITE->value => 'GSC Site'
            ];
        }

        /**
         * @inheritdoc
         */
        public static function getEntityPaths(): array
        {
            return [__DIR__.'/../Entities'];
        }

        /**
         * @inheritdoc
         */
        public function prepareUiConfig(array $channelConfig): array
        {
            $ui = [];
            $ui['gsc_cache_history_range'] = $channelConfig['cache_history_range'] ?? '16 months';
            $ui['gsc_enabled'] = $channelConfig['enabled'] ?? false;
            $ui['gsc_cron_recent_hour'] = $channelConfig['cron_recent_hour'] ?? 5;
            $ui['gsc_cron_recent_minute'] = $channelConfig['cron_recent_minute'] ?? 0;
            $ui['gsc_calculate_synthetics'] = filter_var($channelConfig['calculate_synthetics'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $ui['gsc_granular_sync'] = $channelConfig['granular_sync'] ?? false;
            $ui['gsc_max_workers'] = $channelConfig['max_workers'] ?? 3;

            $ui['gsc'] = [];
            foreach (($channelConfig['sites'] ?? []) as $site) {
                $url = $site['url'];
                if (class_exists('\Anibalealvarezs\ApiDriverCore\Services\ConfigSchemaRegistryService')) {
                    $ui['gsc'][$url] = ConfigSchemaRegistryService::hydrate('google_search_console', 'entity', $site);
                } else {
                    $ui['gsc'][$url] = $site;
                }
            }

            return $ui;
        }

        /**
         * @inheritdoc
         * @throws Exception
         * @throws GuzzleException
         */
        public function initializeEntities(array $config = []): array
        {
            return $this->fetchAvailableAssets(throwOnError: false);
        }

        /**
         * @inheritdoc
         */
        public static function getInstanceRules(): array
        {
            return [
                'history_months'     => 16,
                'entities_sync'      => false,
                'recent_cron_hour'   => 7,
                'recent_cron_minute' => 0,
            ];
        }

        /**
         * @inheritdoc
         */
        public function getConfigurationJs(): string
        {
            $file = __DIR__.'/js/SearchConsoleConfigHandler.js';
            if (file_exists($file)) {
                return file_get_contents($file);
            }

            return "";
        }

        protected function initializeApi(array $config): SearchConsoleApi
        {
            if (!$this->authProvider || !$this->authProvider->hasCredentials()) {
                throw new \Exception("Credentials not configured.");
            }

            $className = (new \ReflectionClass($this))->getShortName();
            $this->logger?->info("DEBUG: $className::initializeApi - START");

            $creds = $this->resolveGoogleCredentials($config);

            return new SearchConsoleApi(
                redirectUrl: $creds['redirectUrl'],
                clientId: $creds['clientId'],
                clientSecret: $creds['clientSecret'],
                refreshToken: $creds['refreshToken'],
                userId: $creds['userId'],
                scopes: $creds['scopes'],
                token: $creds['token'],
                tokenPath: $creds['tokenPath'],
                logger: $this->logger,
                tokenRefresherCallback: $creds['tokenRefresherCallback']
            );
        }

        /**
         * @return InstanceTier
         */
        public function getRequiredInstanceTier(array $config = []): InstanceTier
        {
            $calculateSynthetics = true;

            if (isset($config['calculate_synthetics'])) {
                $calculateSynthetics = filter_var($config['calculate_synthetics'], FILTER_VALIDATE_BOOLEAN);
            }

            return $calculateSynthetics ? InstanceTier::POWERED : InstanceTier::BASIC;
        }
    }
