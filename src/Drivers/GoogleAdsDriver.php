<?php

    namespace Anibalealvarezs\GoogleHubDriver\Drivers;

    use Anibalealvarezs\ApiDriverCore\Classes\AggregationProfileTemplates;
    use Anibalealvarezs\ApiDriverCore\Classes\MetricProfileTemplates;
    use Anibalealvarezs\ApiDriverCore\Helpers\FieldsNormalizerHelper;
    use Anibalealvarezs\ApiDriverCore\Enums\CanonicalCampaignObjective;
    use Anibalealvarezs\ApiDriverCore\Enums\FunnelRole;
    use Anibalealvarezs\ApiDriverCore\Enums\FunnelStage;
    use Anibalealvarezs\ApiDriverCore\Interfaces\AggregationProfileProviderInterface;
    use Anibalealvarezs\ApiDriverCore\Interfaces\CanonicalMetricDictionaryProviderInterface;
    use Anibalealvarezs\ApiDriverCore\Interfaces\FunnelCapabilityProviderInterface;
    use Anibalealvarezs\ApiDriverCore\Interfaces\MetricProfileProviderInterface;
    use Anibalealvarezs\ApiDriverCore\Interfaces\QueryClassifiableInterface;
    use Anibalealvarezs\ApiDriverCore\Traits\HasHierarchicalValidationTrait;
    use Anibalealvarezs\ApiDriverCore\Interfaces\ChanneledAccountableInterface;
    use Anibalealvarezs\ApiDriverCore\Interfaces\SyncDriverInterface;
    use Anibalealvarezs\ApiDriverCore\Traits\SyncDriverTrait;
    use Anibalealvarezs\GoogleHubDriver\Traits\GoogleSyncDriverTrait;
    use Anibalealvarezs\ApiDriverCore\Enums\AssetCategory;
    use Anibalealvarezs\GoogleApi\Services\GoogleAds\GoogleAdsApi;
    use Anibalealvarezs\GoogleHubDriver\Conversions\GoogleAdsMetricConvert;
    use Anibalealvarezs\ApiDriverCore\Services\ConfigSchemaRegistryService;
    use Anibalealvarezs\ApiDriverCore\Helpers\DateHelper;
    use GuzzleHttp\Exception\GuzzleException;
    use Symfony\Component\HttpFoundation\Response;
    use DateTime;
    use Exception;
    use Psr\Log\LoggerInterface;

    class GoogleAdsDriver implements SyncDriverInterface, ChanneledAccountableInterface, MetricProfileProviderInterface, AggregationProfileProviderInterface, CanonicalMetricDictionaryProviderInterface, QueryClassifiableInterface, FunnelCapabilityProviderInterface
    {
        use HasHierarchicalValidationTrait;
        use SyncDriverTrait, GoogleSyncDriverTrait {
            GoogleSyncDriverTrait::storeCredentials insteadof SyncDriverTrait;
            GoogleSyncDriverTrait::getApi insteadof SyncDriverTrait;
            GoogleSyncDriverTrait::boot insteadof SyncDriverTrait;
            GoogleSyncDriverTrait::reset insteadof SyncDriverTrait;
            GoogleSyncDriverTrait::getDateFilterMapping insteadof SyncDriverTrait;
            GoogleSyncDriverTrait::validateConfig insteadof SyncDriverTrait;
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
            return [FunnelRole::PAID_MEDIA];
        }

        public static function getFunnelStageSignals(): array
        {
            return [
                FunnelStage::TOFU->value => [
                    'metrics' => ['impressions'],
                    'spend_metric' => 'spend',
                ],
                FunnelStage::MOFU->value => [
                    'metrics' => ['clicks'],
                    'spend_metric' => 'spend',
                ],
                FunnelStage::BOFU->value => [
                    'metrics' => ['conversions'],
                    'value_metrics' => ['conversions_value', 'revenue'],
                    'spend_metric' => 'spend',
                    'attribution_type' => 'platform_attributed',
                ],
            ];
        }

        public static function supportsObjectiveSplitting(): bool
        {
            return true;
        }

        public static function mapCampaignObjectiveToCanonical(?string $advertisingChannelType, ?string $conversionActionCategory = null): CanonicalCampaignObjective
        {
            $category = strtoupper(trim((string) $conversionActionCategory));
            if ($category !== '') {
                return match ($category) {
                    'PURCHASE', 'STORE_SALE', 'BEGIN_CHECKOUT', 'ADD_TO_CART' => CanonicalCampaignObjective::SALES,
                    'SUBMIT_LEAD_FORM', 'SIGNUP', 'PHONE_CALL_LEAD', 'IMPORTED_LEAD', 'QUALIFIED_LEAD', 'CONVERTED_LEAD', 'BOOK_APPOINTMENT', 'REQUEST_QUOTE', 'CONTACT' => CanonicalCampaignObjective::LEADS,
                    'DOWNLOAD' => CanonicalCampaignObjective::APP_PROMOTION,
                    'PAGE_VIEW', 'ENGAGEMENT', 'OUTBOUND_CLICK' => CanonicalCampaignObjective::ENGAGEMENT,
                    default => CanonicalCampaignObjective::OTHER,
                };
            }

            $channelType = strtoupper(trim((string) $advertisingChannelType));

            return match ($channelType) {
                'DISPLAY', 'VIDEO', 'DEMAND_GEN' => CanonicalCampaignObjective::AWARENESS,
                'DISCOVERY', 'SMART' => CanonicalCampaignObjective::TRAFFIC,
                'SEARCH', 'PERFORMANCE_MAX', 'SHOPPING', 'LOCAL', 'HOTEL', 'TRAVEL' => CanonicalCampaignObjective::SALES,
                'MULTI_CHANNEL' => CanonicalCampaignObjective::APP_PROMOTION,
                default => CanonicalCampaignObjective::OTHER,
            };
        }

        public static function getIdentityBridgeCapabilities(): array
        {
            return [
                'participates_in_journeys' => true,
                'identity_keys' => ['utm_campaign', 'utm_source', 'utm_medium', 'gclid'],
                'role' => 'touchpoint',
            ];
        }

        protected ?GoogleAdsApi $api = null;

        public function setApi(GoogleAdsApi $api): self
        {
            $this->api = $api;
            return $this;
        }

        /**
         * @throws Exception
         */
        public function getApi(array $config = []): GoogleAdsApi
        {
            if ($this->api !== null) {
                return $this->api;
            }

            if (!$this->authProvider || !$this->authProvider->hasCredentials()) {
                throw new Exception("Credentials not configured.");
            }

            if (empty($config) && $this->authProvider instanceof \Anibalealvarezs\ApiDriverCore\Auth\BaseAuthProvider) {
                $config = $this->authProvider->getConfig();
            }

            return $this->initializeApi($config);
        }

        public static function getProviderLabel(): string
        {
            return 'Google Ads';
        }

        public static function getProviderName(): string
        {
            return 'google_ads';
        }

        public static function getCommonConfigKey(): ?string
        {
            return self::getProviderName();
        }

        public static function getEnvMapping(): array
        {
            return [
                self::getProviderName() => [
                    'GOOGLE_CLIENT_ID'             => 'client_id',
                    'GOOGLE_CLIENT_SECRET'         => 'client_secret',
                    'GOOGLE_REFRESH_TOKEN'         => 'refresh_token',
                    'GOOGLE_USER_ID'               => 'user_id',
                    'GOOGLE_REDIRECT_URI'          => 'redirect_uri',
                    'GOOGLE_TOKEN_PATH'            => 'token_path',
                    'GOOGLE_ADS_DEVELOPER_TOKEN'   => 'developer_token',
                    'GOOGLE_ADS_LOGIN_CUSTOMER_ID' => 'login_customer_id',
                ]
            ];
        }

        protected function initializeApi(array $config): GoogleAdsApi
        {
            if (!$this->authProvider || !$this->authProvider->hasCredentials()) {
                throw new Exception("Credentials not configured.");
            }

            $className = (new \ReflectionClass($this))->getShortName();
            $this->logger?->info("DEBUG: $className::initializeApi - START");

            $creds = $this->resolveGoogleCredentials($config);

            $channelsConfig = \Anibalealvarezs\ApiDriverCore\Helpers\Helpers::getChannelsConfig()['google_ads'] ?? [];
            $developerToken = $config['developer_token']
                ?? $config['google_ads']['developer_token']
                ?? $channelsConfig['developer_token']
                ?? $_ENV['GOOGLE_ADS_DEVELOPER_TOKEN']
                ?? getenv('GOOGLE_ADS_DEVELOPER_TOKEN')
                ?: '';

            $loginCustomerId = $config['login_customer_id']
                ?? $config['google_ads']['login_customer_id']
                ?? $channelsConfig['login_customer_id']
                ?? $_ENV['GOOGLE_ADS_LOGIN_CUSTOMER_ID']
                ?? getenv('GOOGLE_ADS_LOGIN_CUSTOMER_ID')
                ?: null;

            return new GoogleAdsApi(
                redirectUrl: $creds['redirectUrl'],
                clientId: $creds['clientId'],
                clientSecret: $creds['clientSecret'],
                refreshToken: $creds['refreshToken'],
                userId: $creds['userId'],
                developerToken: $developerToken,
                loginCustomerId: $loginCustomerId,
                scopes: $creds['scopes'],
                token: $creds['token'],
                tokenPath: $creds['tokenPath'],
                logger: $this->logger,
                tokenRefresherCallback: $creds['tokenRefresherCallback']
            );
        }

        public function getUpdatableCredentials(): array
        {
            return [
                'GOOGLE_REFRESH_TOKEN',
                'GOOGLE_USER_ID',
                'GOOGLE_CLIENT_ID',
                'GOOGLE_CLIENT_SECRET',
                'GOOGLE_ADS_DEVELOPER_TOKEN',
                'GOOGLE_ADS_LOGIN_CUSTOMER_ID'
            ];
        }

        private const int DEFAULT_MAX_WORKERS = 3;

        public static function getMetricProfiles(): array
        {
            return [
                MetricProfileTemplates::campaignBreakdown(
                    channel: 'google_ads',
                    key: 'google_ads_campaign',
                    label: 'Google Ads Campaign'
                ),
                MetricProfileTemplates::adGroupBreakdown(
                    channel: 'google_ads',
                    key: 'google_ads_ad_group',
                    label: 'Google Ads Ad Group'
                ),
                MetricProfileTemplates::adCreativeBreakdown(
                    channel: 'google_ads',
                    key: 'google_ads_ad',
                    label: 'Google Ads Ad'
                ),
                [
                    'key'           => 'google_ads_search_term',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Search Terms',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'channeledAdGroup', 'query', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'channeledAdGroup', 'query', 'name', 'period'],
                        'groupable_fields' => ['query', 'channeledCampaign', 'channeledAdGroup'],
                        'index_hints'      => [
                            ['channel', 'name', 'period', 'query'],
                            ['channel', 'channeledAccount', 'channeledCampaign', 'channeledAdGroup', 'query', 'dimensionSet', 'name'],
                        ],
                    ],
                ],
                [
                    'key'           => 'google_ads_pmax_network',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads PMax Network Breakdown',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'device', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'device', 'dimensions.ad_network_type'],
                        'index_hints'      => [
                            ['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name'],
                        ],
                    ],
                ],
                [
                    'key'           => 'google_ads_pmax_placement',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads PMax Placements',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'dimensions.placement', 'dimensions.placement_type'],
                        'index_hints'      => [
                            ['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name'],
                        ],
                    ],
                ],
                [
                    'key'           => 'google_ads_hourly',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Hourly Breakdown',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'dimensions.hour'],
                        'index_hints'      => [
                            ['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name'],
                        ],
                    ],
                ],
                [
                    'key'           => 'google_ads_conversion_action',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Conversion Action Breakdown',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'dimensions.conversion_action_name', 'dimensions.conversion_action_category'],
                        'index_hints'      => [
                            ['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name'],
                        ],
                    ],
                ],
                [
                    'key'           => 'google_ads_geographic',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Geographic Breakdown',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'country', 'state', 'city', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'country', 'state', 'city', 'dimensions.geo_location_type'],
                        'index_hints'      => [
                            ['channel', 'channeledAccount', 'channeledCampaign', 'country', 'dimensionSet', 'name'],
                        ],
                    ],
                ],
                [
                    'key'           => 'google_ads_pmax_search_insight',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads PMax Search Term Insights',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'query', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'query', 'dimensions.search_category'],
                        'index_hints'      => [
                            ['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name'],
                        ],
                    ],
                ],
                [
                    'key'           => 'google_ads_pmax_asset',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads PMax Asset Group Assets',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'channeledAdGroup', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'channeledAdGroup', 'dimensions.asset_field_type'],
                        'index_hints'      => [
                            ['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name'],
                        ],
                    ],
                ],
                [
                    'key'           => 'google_ads_audience',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Audience Breakdown',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'dimensions.audience_name', 'dimensions.audience_type'],
                        'index_hints'      => [['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name']],
                    ],
                ],
                [
                    'key'           => 'google_ads_demographics_age',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Demographics (Age)',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'dimensions.age_range'],
                        'index_hints'      => [['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name']],
                    ],
                ],
                [
                    'key'           => 'google_ads_demographics_gender',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Demographics (Gender)',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'dimensions.gender'],
                        'index_hints'      => [['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name']],
                    ],
                ],
                [
                    'key'           => 'google_ads_demographics_income',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Demographics (Income)',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'dimensions.income_range'],
                        'index_hints'      => [['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name']],
                    ],
                ],
                [
                    'key'           => 'google_ads_demographics_parental',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Demographics (Parental Status)',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'dimensions.parental_status'],
                        'index_hints'      => [['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name']],
                    ],
                ],
                [
                    'key'           => 'google_ads_keyword',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Bidded Keywords',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'dimensions.keyword_text', 'dimensions.keyword_match_type'],
                        'index_hints'      => [['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name']],
                    ],
                ],
                [
                    'key'           => 'google_ads_shopping_product',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Shopping Products',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'dimensions.product_item_id', 'dimensions.product_title', 'dimensions.product_brand'],
                        'index_hints'      => [['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name']],
                    ],
                ],
                [
                    'key'           => 'google_ads_landing_page',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Landing Pages',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'dimensions.landing_page_url'],
                        'index_hints'      => [['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name']],
                    ],
                ],
                [
                    'key'           => 'google_ads_network',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Ad Network Breakdown',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'dimensions.ad_network_type'],
                        'index_hints'      => [['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name']],
                    ],
                ],
                [
                    'key'           => 'google_ads_placement',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Display/Video Placements',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'dimensions.placement', 'dimensions.placement_type'],
                        'index_hints'      => [['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name']],
                    ],
                ],
                [
                    'key'           => 'google_ads_campaign_asset',
                    'channel'       => 'google_ads',
                    'label'         => 'Google Ads Campaign Assets',
                    'metric_config' => [
                        'required_fields'  => ['account', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'channel', 'name', 'period'],
                        'common_filters'   => ['account', 'channeledAccount', 'channeledCampaign', 'name', 'period'],
                        'groupable_fields' => ['channeledCampaign', 'dimensions.asset_field_type', 'dimensions.asset_name'],
                        'index_hints'      => [['channel', 'channeledAccount', 'channeledCampaign', 'dimensionSet', 'name']],
                    ],
                ],
            ];
        }

        public static function getAggregationProfiles(): array
        {
            return [
                AggregationProfileTemplates::adsHierarchyProfile(
                    channel: 'google_ads',
                    key: 'google_ads_hierarchy',
                    label: 'Google Ads Hierarchy',
                    overrides: [
                        'metric_definitions' => self::getEntityMetricDefinitions(),
                    ]
                ),
            ];
        }

        /**
         * Declares verified entity-backed metrics for Google Ads (campaigns, ad groups, ads).
         */
        public static function getEntityMetricDefinitions(): array
        {
            return [
                'campaigns.records' => [
                    'version' => 1,
                    'producer' => 'catalog_entity@1',
                    'entity_type' => 'campaigns',
                    'measure' => 'campaign_count',
                    'label' => 'Synced campaigns',
                    'unit' => 'campaigns',
                    'reducer' => 'count_distinct',
                    'query' => [
                        'temporal_grains' => ['daily', 'monthly', 'lifetime'],
                        'breakdowns' => ['status', 'objective'],
                        'dimensions' => ['status', 'objective'],
                        'filters' => [],
                    ],
                ],
                'campaigns.total_budget' => [
                    'version' => 1,
                    'producer' => 'catalog_entity@1',
                    'entity_type' => 'campaigns',
                    'measure' => 'total_budget',
                    'label' => 'Total campaign budget',
                    'unit' => 'currency',
                    'reducer' => 'sum',
                    'query' => [
                        'temporal_grains' => ['lifetime'],
                        'breakdowns' => ['status'],
                        'dimensions' => ['status'],
                        'filters' => [],
                    ],
                ],
                'campaigns.average_budget' => [
                    'version' => 1,
                    'producer' => 'catalog_entity@1',
                    'entity_type' => 'campaigns',
                    'measure' => 'average_budget',
                    'label' => 'Average campaign budget',
                    'unit' => 'currency',
                    'reducer' => 'avg',
                    'query' => [
                        'temporal_grains' => ['lifetime'],
                        'breakdowns' => ['status'],
                        'dimensions' => ['status'],
                        'filters' => [],
                    ],
                ],
                'ads.groups' => [
                    'version' => 1,
                    'producer' => 'catalog_entity@1',
                    'entity_type' => 'ad-groups',
                    'measure' => 'ad_group_count',
                    'label' => 'Synced ad groups',
                    'unit' => 'ad_groups',
                    'reducer' => 'count_distinct',
                    'query' => [
                        'temporal_grains' => ['daily', 'monthly', 'lifetime'],
                        'breakdowns' => ['status', 'campaign'],
                        'dimensions' => ['status', 'campaign'],
                        'filters' => [],
                    ],
                ],
                'ads.records' => [
                    'version' => 1,
                    'producer' => 'catalog_entity@1',
                    'entity_type' => 'ads',
                    'measure' => 'ad_count',
                    'label' => 'Synced ads',
                    'unit' => 'ads',
                    'reducer' => 'count_distinct',
                    'query' => [
                        'temporal_grains' => ['daily', 'monthly', 'lifetime'],
                        'breakdowns' => ['status', 'campaign', 'ad_group'],
                        'dimensions' => ['status', 'campaign', 'ad_group'],
                        'filters' => [],
                    ],
                ],
            ];
        }

        public static function getCanonicalMetricDictionary(): array
        {
            return [
                'spend'               => ['metrics.cost_micros', 'spend'],
                'clicks'              => ['metrics.clicks', 'clicks'],
                'impressions'         => ['metrics.impressions', 'impressions'],
                'conversions'         => ['metrics.conversions', 'conversions'],
                'total_revenue'       => ['metrics.conversions_value', 'conversions_value', 'conversion_value', 'revenue'],
                'conversion_value'    => ['metrics.conversions_value', 'conversions_value', 'conversion_value', 'revenue'],
                'revenue'             => ['metrics.conversions_value', 'conversions_value', 'conversion_value', 'revenue'],
                'roas_purchase'       => ['metrics.roas_purchase', 'roas_purchase'],
                'cost_per_conversion' => ['metrics.cost_per_conversion', 'cost_per_conversion'],
                'cpc'                 => ['metrics.average_cpc', 'cpc'],
                'ctr'                 => ['metrics.ctr', 'ctr'],
                'conversion_rate'     => ['metrics.conversions_from_interactions_rate', 'conversion_rate'],
                'video_views'                         => ['metrics.video_views', 'video_views'],
                'phone_calls'                         => ['metrics.phone_calls', 'phone_calls'],
                'phone_impressions'                   => ['metrics.phone_impressions', 'phone_impressions'],
                'search_impression_share'             => ['metrics.search_impression_share', 'search_impression_share'],
                'search_budget_lost_impression_share' => ['metrics.search_budget_lost_impression_share', 'search_budget_lost_impression_share'],
                'search_rank_lost_impression_share'   => ['metrics.search_rank_lost_impression_share', 'search_rank_lost_impression_share'],
                'search_term'                         => ['search_term_view.search_term', 'query'],
            ];
        }

        public static function getPlatformEntityIdField(): string
        {
            return 'customer_id';
        }

        public static function getDefaultMaxWorkers(): int
        {
            return self::DEFAULT_MAX_WORKERS;
        }

        public static function getPublicResources(): array
        {
            return ['metrics' => 'gads_metrics', 'campaigns' => 'gads_campaigns'];
        }

        public static function getChannelLabel(): string
        {
            return 'Google Ads';
        }

        public static function getChannelIcon(): string
        {
            return 'G';
        }

        public static function getRoutes(): array
        {
            return [];
        }

        public static function getRateLimitWhitelist(): array
        {
            return [];
        }

        public function getChannel(): string
        {
            return 'google_ads';
        }

        public function validateAuthentication(): array
        {
            if (!$this->authProvider || !$this->authProvider->hasCredentials()) {
                return [
                    'success' => false,
                    'message' => 'Credentials not configured.',
                    'details' => []
                ];
            }

            return [
                'success' => true,
                'message' => 'Authentication is valid.',
                'details' => []
            ];
        }

        public function updateConfiguration(array $newData, array $currentConfig): array
        {
            $selectedAssets = $newData['assets']['ad_accounts'] ?? $newData['assets']['google_ads'] ?? [];
            $enabled = $newData['enabled'] ?? false;
            $historyRange = $newData['cache_history_range'] ?? null;
            $featureToggles = $newData['feature_toggles'] ?? [];

            if (!isset($currentConfig['channels']['google_ads'])) {
                $currentConfig['channels']['google_ads'] = [];
            }

            $chanCfg = &$currentConfig['channels']['google_ads'];

            if ($historyRange) {
                $chanCfg['cache_history_range'] = $historyRange;
            }

            foreach (['cron_recent_hour', 'cron_recent_minute'] as $key) {
                if (isset($featureToggles[$key])) {
                    $chanCfg[$key] = (int)$featureToggles[$key];
                }
            }

            $chanCfg['enabled'] = $enabled;
            if (!empty($newData['developer_token'])) {
                $chanCfg['developer_token'] = $newData['developer_token'];
            }
            if (isset($newData['granular_sync'])) {
                $chanCfg['granular_sync'] = filter_var($newData['granular_sync'], FILTER_VALIDATE_BOOLEAN);
            }
            if (isset($newData['max_workers'])) {
                $chanCfg['max_workers'] = (int)$newData['max_workers'];
            }

            // Map level and metric feature toggles into AD_ACCOUNT config block
            $gadsToggles = [
                'campaigns',
                'adgroups',
                'ads',
                'asset_groups',
                'ad_account_metrics',
                'campaign_metrics',
                'adgroup_metrics',
                'ad_metrics',
                'search_term_metrics',
                'pmax_network_metrics',
                'pmax_placement_metrics',
                'hourly_metrics',
                'conversion_action_metrics',
                'geographic_metrics',
                'geographic_include_region',
                'geographic_include_city',
                'pmax_search_insight',
                'pmax_asset',
            ];
            foreach ($gadsToggles as $toggleKey) {
                if (isset($featureToggles[$toggleKey])) {
                    $chanCfg['AD_ACCOUNT'][$toggleKey] = (bool)$featureToggles[$toggleKey];
                }
            }

            // Map two-scope breakdown configuration (PMax & Non-PMax)
            foreach (['pmax_enabled', 'non_pmax_enabled'] as $scopeFlag) {
                if (array_key_exists($scopeFlag, $featureToggles)) {
                    $chanCfg['AD_ACCOUNT'][$scopeFlag] = filter_var($featureToggles[$scopeFlag], FILTER_VALIDATE_BOOLEAN);
                } elseif (array_key_exists($scopeFlag, $newData)) {
                    $chanCfg['AD_ACCOUNT'][$scopeFlag] = filter_var($newData[$scopeFlag], FILTER_VALIDATE_BOOLEAN);
                }
            }
            foreach (['pmax_breakdowns', 'non_pmax_breakdowns'] as $scopeList) {
                if (array_key_exists($scopeList, $featureToggles) && is_array($featureToggles[$scopeList])) {
                    $chanCfg['AD_ACCOUNT'][$scopeList] = array_values(array_unique(array_map('strval', $featureToggles[$scopeList])));
                } elseif (array_key_exists($scopeList, $newData) && is_array($newData[$scopeList])) {
                    $chanCfg['AD_ACCOUNT'][$scopeList] = array_values(array_unique(array_map('strval', $newData[$scopeList])));
                }
            }

            $newAccountsList = [];
            foreach ($selectedAssets as $pData) {
                $item = [
                    'id'          => $pData['id'] ?? null,
                    'name'        => $pData['name'] ?? null,
                    'enabled'     => filter_var($pData['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'lost_access' => filter_var($pData['lost_access'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'data'        => $pData['data'] ?? [],
                ];
                $newAccountsList[] = $item;
            }
            $chanCfg['ad_accounts'] = $newAccountsList;

            return $currentConfig;
        }

        /**
         * @inheritdoc
         * @throws Exception|GuzzleException
         */
        public function fetchAvailableAssets(bool $throwOnError = false, array $config = []): array
        {
            if (!$this->authProvider || !$this->authProvider->hasCredentials()) {
                return [];
            }

            try {
                $api = $this->getApi();
                $accessibleCustomers = $api->getAccessibleCustomers();
                $resourceNames = $accessibleCustomers['resourceNames'] ?? [];
                
                $adAccounts = [];

                foreach ($resourceNames as $resourceName) {
                    $customerId = str_replace('customers/', '', $resourceName);
                    
                    try {
                        $clientsResponse = $api->getCustomerClients($customerId);
                        $clients = $clientsResponse['results'] ?? [];
                        
                        // First pass: find the manager account name if this customer is a manager
                        $managerName = null;
                        foreach ($clients as $clientWrapper) {
                            $c = $clientWrapper['customerClient'] ?? null;
                            if ($c && (string)($c['id'] ?? '') === (string)$customerId) {
                                if (!empty($c['manager'])) {
                                    $managerName = $c['descriptiveName'] ?? "Manager ($customerId)";
                                }
                                break;
                            }
                        }

                        foreach ($clients as $clientWrapper) {
                            $client = $clientWrapper['customerClient'] ?? null;
                            if (!$client || !empty($client['hidden'])) {
                                continue;
                            }

                            // If this account is a manager account, ignore it (cannot hold campaigns or ad delivery data)
                            if (!empty($client['manager'])) {
                                continue;
                            }

                            $clientId = (string)$client['id'];

                            // Attach parent manager information and routing header credentials
                            if ($managerName) {
                                $client['login_customer_id'] = $customerId;
                                $client['manager_name'] = $managerName;
                            }

                            $adAccounts[$clientId] = [
                                'id'   => $clientId,
                                'name' => $client['descriptiveName'] ?? 'Unknown Account ' . $clientId,
                                'data' => $client
                            ];
                        }
                    } catch (Exception $e) {
                        $this->logger?->warning("Could not fetch customer clients for accessible customer {$customerId}: " . $e->getMessage());
                    }
                }

                return ['ad_accounts' => array_values($adAccounts)];

            } catch (Exception $e) {
                if ($throwOnError) {
                    throw $e;
                }
                $this->logger?->error("Google Ads Asset fetch error: " . $e->getMessage());

                return [];
            }
        }

        /**
         * @inheritdoc
         */
        public function syncEntities(string $entity, \DateTime $startDate, \DateTime $endDate, array $config = [], ?callable $shouldContinue = null, ?callable $identityMapper = null): Response
        {
            try {
                /** @var GoogleAdsApi $api */
                $api = $this->getApi();
                $results = [];

                $accounts = [];
                if (!empty($config['ad_accounts'])) {
                    foreach ($config['ad_accounts'] as $acc) {
                        if (!empty($acc['enabled']) && !empty($acc['id'])) {
                            $accounts[] = $acc;
                        }
                    }
                }

                // If no enabled ad accounts are configured, return clean success rather than failing
                if (empty($accounts)) {
                    $this->logger?->info("No enabled Google Ads accounts found for entity sync ($entity).");
                    return new Response(json_encode(['status' => 'success', 'results' => []]), 200, ['Content-Type' => 'application/json']);
                }

                foreach ($accounts as $account) {
                    if ($shouldContinue && !$shouldContinue()) {
                        throw new Exception("Sync aborted by the orchestrator.");
                    }

                    $customerId = (string)$account['id'];
                    $accData = $account['data'] ?? ($account['account_data'] ?? []);
                    $loginCustomerId = $accData['login_customer_id'] ?? null;
                    if ($loginCustomerId && method_exists($api, 'setLoginCustomerId')) {
                        $api->setLoginCustomerId($loginCustomerId);
                    }

                    switch ($entity) {
                        case 'entities':
                            // Sync campaigns, ad groups, and ads together
                            $campData = $api->getCampaigns(
                                $customerId,
                                "campaign.id, campaign.name, campaign.status, campaign.advertising_channel_type, campaign.start_date_time, campaign.end_date_time"
                            );
                            if (!empty($campData['results'])) {
                                $results[$customerId]['campaigns'] = $campData['results'];
                                if ($this->dataProcessor) {
                                    $campaignEntities = \Anibalealvarezs\GoogleHubDriver\Conversions\GoogleAdsEntityConvert::campaigns($campData['results'], $customerId);
                                    if ($campaignEntities->count() > 0) {
                                        ($this->dataProcessor)($campaignEntities, 'campaign');
                                    }
                                }
                            }

                            $adGroupsData = $api->getAdGroups(
                                $customerId,
                                "ad_group.id, ad_group.name, ad_group.status, campaign.id, ad_group.type"
                            );
                            if (!empty($adGroupsData['results'])) {
                                $results[$customerId]['ad_groups'] = $adGroupsData['results'];
                                if ($this->dataProcessor) {
                                    $adGroupEntities = \Anibalealvarezs\GoogleHubDriver\Conversions\GoogleAdsEntityConvert::adGroups($adGroupsData['results'], $customerId);
                                    if ($adGroupEntities->count() > 0) {
                                        ($this->dataProcessor)($adGroupEntities, 'ad_group');
                                    }
                                }
                            }

                            $adsData = $api->getAds(
                                $customerId,
                                "ad_group_ad.ad.id, ad_group_ad.ad.name, ad_group_ad.status, ad_group.id, campaign.id, ad_group_ad.ad.type, ad_group_ad.ad.final_urls"
                            );
                            if (!empty($adsData['results'])) {
                                $results[$customerId]['ads'] = $adsData['results'];
                                if ($this->dataProcessor) {
                                    $adEntities = \Anibalealvarezs\GoogleHubDriver\Conversions\GoogleAdsEntityConvert::ads($adsData['results'], $customerId);
                                    if ($adEntities->count() > 0) {
                                        ($this->dataProcessor)($adEntities, 'ad');
                                    }
                                }
                            }

                            if (method_exists($api, 'getAssetGroups')) {
                                try {
                                    $assetGroupsData = $api->getAssetGroups($customerId);
                                    if (!empty($assetGroupsData['results'])) {
                                        $results[$customerId]['asset_groups'] = $assetGroupsData['results'];
                                        if ($this->dataProcessor) {
                                            $agEntities = \Anibalealvarezs\GoogleHubDriver\Conversions\GoogleAdsEntityConvert::assetGroups($assetGroupsData['results'], $customerId);
                                            if ($agEntities->count() > 0) {
                                                ($this->dataProcessor)($agEntities, 'ad_group');
                                            }
                                        }
                                    }
                                } catch (Exception $age) {
                                    $this->logger?->warning("Could not sync Google Ads asset_groups for Customer $customerId: " . $age->getMessage());
                                }
                            }

                            if (method_exists($api, 'getAssetGroupAssets')) {
                                try {
                                    $assetGroupAssetsData = $api->getAssetGroupAssets($customerId);
                                    if (!empty($assetGroupAssetsData['results'])) {
                                        $results[$customerId]['asset_group_assets'] = $assetGroupAssetsData['results'];
                                        if ($this->dataProcessor) {
                                            $agaEntities = \Anibalealvarezs\GoogleHubDriver\Conversions\GoogleAdsEntityConvert::assetGroupAssets($assetGroupAssetsData['results'], $customerId);
                                            if ($agaEntities->count() > 0) {
                                                ($this->dataProcessor)($agaEntities, 'ad');
                                            }
                                        }
                                    }
                                } catch (Exception $agae) {
                                    $this->logger?->warning("Could not sync Google Ads asset_group_assets for Customer $customerId: " . $agae->getMessage());
                                }
                            }
                            break;
                        case 'asset_group':
                            if (method_exists($api, 'getAssetGroups')) {
                                $assetGroupsData = $api->getAssetGroups($customerId);
                                if (!empty($assetGroupsData['results'])) {
                                    $results[$customerId]['asset_groups'] = $assetGroupsData['results'];
                                }
                            }
                            break;
                        case 'campaign':
                            $campaignsData = $api->getCampaigns(
                                $customerId,
                                "campaign.id, campaign.name, campaign.status, campaign.advertising_channel_type, campaign.start_date_time, campaign.end_date_time"
                            );
                            if (!empty($campaignsData['results'])) {
                                $results[$customerId]['campaigns'] = $campaignsData['results'];
                            }
                            break;
                        case 'ad_group':
                        case 'adset':
                            $adGroupsData = $api->getAdGroups(
                                $customerId,
                                "ad_group.id, ad_group.name, ad_group.status, campaign.id, ad_group.type"
                            );
                            if (!empty($adGroupsData['results'])) {
                                $results[$customerId]['ad_groups'] = $adGroupsData['results'];
                            }
                            break;
                        case 'ad':
                        case 'creative':
                            $adsData = $api->getAds(
                                $customerId,
                                "ad_group_ad.ad.id, ad_group_ad.ad.name, ad_group_ad.status, ad_group.id, campaign.id, ad_group_ad.ad.type, ad_group_ad.ad.final_urls"
                            );
                            if (!empty($adsData['results'])) {
                                $results[$customerId]['ads'] = $adsData['results'];
                            }
                            break;
                        default:
                            throw new Exception("Entity sync for '{$entity}' not implemented in GoogleAdsDriver");
                    }
                }

                return new Response(json_encode(['status' => 'success', 'results' => $results]), 200, ['Content-Type' => 'application/json']);
            } catch (Exception $e) {
                $this->logger?->error("Error syncing Google Ads entities: " . $e->getMessage());
                return new Response(json_encode(['status' => 'error', 'message' => $e->getMessage()]), 500, ['Content-Type' => 'application/json']);
            }
        }

        /**
         * @inheritdoc
         */
        public function sync(\DateTime $startDate, \DateTime $endDate, array $config = [], ?callable $shouldContinue = null, ?callable $identityMapper = null): Response
        {
            $entity = $config['entity'] ?? 'metrics';
            $isMetrics = in_array($entity, ['metric', 'metrics', 'channeled_metric', 'channeled_metrics'], true);
            if (!$isMetrics) {
                return $this->syncEntities($entity, $startDate, $endDate, $config, $shouldContinue, $identityMapper);
            }

            $api = $this->getApi();
            $accountsToProcess = $config['ad_accounts'] ?? [];
            $chunkSize = $config['cache_chunk_size'] ?? '1 week';
            $targetAccountId = $config['account_id'] ?? null;
            $cleanTargetId = $targetAccountId ? ltrim((string)$targetAccountId, '#') : null;

            // 1. Batch Resolve Customer / Ad Accounts via Oracle Identity Mapper
            $caMap = [];
            if ($identityMapper && !empty($accountsToProcess)) {
                $aIds = [];
                foreach ($accountsToProcess as $account) {
                    $id = (string)($account['id'] ?? $account);
                    if ($id) {
                        $cleanId = self::getPlatformId(['id' => $id], AssetCategory::IDENTITY, 'google_ads_account');
                        if ($cleanTargetId && $cleanTargetId !== $cleanId) {
                            continue;
                        }
                        $aIds[] = $cleanId;
                    }
                }
                $caMap = $identityMapper('channeled_accounts', ['platform_ids' => $aIds]) ?? [];
            }

            $totalStats = ['metrics' => 0, 'rows' => 0, 'duplicates' => 0];
            $consecutiveFailures = 0;
            $maxConsecutiveFailures = 5;

            $metricsList = $config['metrics_list'] ?? 'metrics.cost_micros, metrics.impressions, metrics.clicks, metrics.conversions, metrics.conversions_value, metrics.cost_per_conversion, metrics.average_cpc';
            $requestedMetrics = array_map('trim', explode(',', $metricsList));

            foreach ($accountsToProcess as $account) {
                $accountPlatformIdRaw = (string)($account['id'] ?? $account);
                if (!$accountPlatformIdRaw) {
                    continue;
                }

                $accountPlatformId = self::getPlatformId(['id' => $accountPlatformIdRaw], AssetCategory::IDENTITY, 'google_ads_account');
                if ($cleanTargetId && $cleanTargetId !== $accountPlatformId) {
                    continue;
                }

                try {
                    $accCfg = $account['account_data'] ?? $account;
                    if (isset($accCfg['enabled']) && !$accCfg['enabled']) {
                        $this->logger?->info("Skipping Google Ads sync for account $accountPlatformId (disabled in config)");
                        continue;
                    }

                    if (!empty($accCfg['lost_access'])) {
                        $this->logger?->info("Skipping Google Ads sync for account $accountPlatformId (lost access)");
                        continue;
                    }

                    $caObject = $caMap[$accountPlatformId] ?? (new \Anibalealvarezs\ApiDriverCore\Classes\UniversalEntity())->setPlatformId($accountPlatformId);
                    $levelsToFetch = $this->resolveLevelsToFetch($accCfg, $config);

                    $accData = $accCfg['data'] ?? ($account['data'] ?? []);
                    $loginCustomerId = $accData['login_customer_id'] ?? null;
                    if ($loginCustomerId && method_exists($api, 'setLoginCustomerId')) {
                        $api->setLoginCustomerId($loginCustomerId);
                    }
                    $chunks = DateHelper::getDateChunks($startDate->format('Y-m-d'), $endDate->format('Y-m-d'), $chunkSize);
                    $pmaxCampaignIds = null;

                    foreach ($chunks as $chunk) {
                        foreach ($levelsToFetch as $level) {
                            if ($shouldContinue && !$shouldContinue()) {
                                throw new Exception("Sync aborted by the orchestrator.");
                            }

                            $this->logger?->info(">>> INICIO: Sincronizando métricas de Google Ads para Customer: $accountPlatformId (Level: $level | Timeframe: {$chunk['start']} a {$chunk['end']})");

                            $data = $api->getMetricsForLevel(
                                customerId: $accountPlatformId,
                                level: $level,
                                startDate: $chunk['start'],
                                endDate: $chunk['end'],
                                metrics: $requestedMetrics,
                                segments: ['segments.date', 'segments.device']
                            );

                            $rows = $data['results'] ?? [];

                            if (!empty($rows)) {
                                $accountCurrency = $accData['currency_code'] ?? ($accData['currency'] ?? null);
                                $collection = GoogleAdsMetricConvert::metrics(
                                    rows: $rows,
                                    channeledAccount: $caObject ?? $accountPlatformId,
                                    level: $level,
                                    logger: $this->logger,
                                    account: (method_exists($caObject, 'getAccount')) ? $caObject->getAccount() : ($config['accounts_group_name'] ?? 'Default'),
                                    currency: $accountCurrency
                                );

                                if ($this->dataProcessor && $collection->count() > 0) {
                                    $this->validateHierarchicalIntegrity(collection: $collection, type: \Anibalealvarezs\ApiDriverCore\Enums\HierarchyType::MARKETING);

                                    $result = ($this->dataProcessor)($collection, $this->logger);

                                    $metricsCount = $result['metrics'] ?? $collection->count();
                                    $processedRows = $result['rows'] ?? count($rows);
                                    $duplicates = $result['duplicates'] ?? 0;

                                    $totalStats['metrics'] += $metricsCount;
                                    $totalStats['rows'] += $processedRows;
                                    $totalStats['duplicates'] += $duplicates;

                                    $this->logger?->info("<<< EXITO: Sincronización completada para Customer: $accountPlatformId (Level: $level). Métricas: $metricsCount | Filas: $processedRows | Duplicados: $duplicates");
                                }
                            } else {
                                $this->logger?->info("--- INFO: No se encontraron datos de Google Ads para Customer: $accountPlatformId (Level: $level)");
                            }

                            // If fetching at 'ad' level, also fetch campaign-level metrics for PERFORMANCE_MAX and SHOPPING
                            // which have no traditional ad_group_ad entities, preventing under-reporting or double-counting.
                            if ($level === 'ad') {
                                try {
                                    $pmaxData = $api->getMetricsForLevel(
                                        customerId: $accountPlatformId,
                                        level: 'campaign',
                                        startDate: $chunk['start'],
                                        endDate: $chunk['end'],
                                        metrics: $requestedMetrics,
                                        segments: ['segments.date', 'segments.device'],
                                        where: "campaign.advertising_channel_type IN ('PERFORMANCE_MAX', 'SHOPPING')"
                                    );

                                    $pmaxRows = $pmaxData['results'] ?? [];
                                    if (!empty($pmaxRows)) {
                                        $pmaxCollection = GoogleAdsMetricConvert::campaignMetrics(
                                            rows: $pmaxRows,
                                            logger: $this->logger,
                                            channeledAccount: $caObject ?? $accountPlatformId,
                                            account: (method_exists($caObject, 'getAccount')) ? $caObject->getAccount() : ($config['accounts_group_name'] ?? 'Default')
                                        );

                                        if ($this->dataProcessor && $pmaxCollection->count() > 0) {
                                            $this->validateHierarchicalIntegrity(collection: $pmaxCollection, type: \Anibalealvarezs\ApiDriverCore\Enums\HierarchyType::MARKETING);

                                            $result = ($this->dataProcessor)($pmaxCollection, $this->logger);
                                            $metricsCount = $result['metrics'] ?? $pmaxCollection->count();
                                            $processedRows = $result['rows'] ?? count($pmaxRows);
                                            $duplicates = $result['duplicates'] ?? 0;

                                            $totalStats['metrics'] += $metricsCount;
                                            $totalStats['rows'] += $processedRows;
                                            $totalStats['duplicates'] += $duplicates;

                                            $this->logger?->info("<<< EXITO: PMax/Shopping metrics sincronizadas para Customer: $accountPlatformId. Métricas: $metricsCount | Filas: $processedRows");
                                        }
                                    }
                                } catch (Exception $pe) {
                                    $this->logger?->warning("Could not sync PMax/Shopping metrics for Customer $accountPlatformId: " . $pe->getMessage());
                                }
                            }
                        }

                        // Isolated breakdown passes (tagged with report_pass to prevent double counting)
                        $breakdownPasses = $this->resolveBreakdownPassesToFetch($accCfg, $config, $levelsToFetch);
                        $accountCurrency = $accData['currency_code'] ?? ($accData['currency'] ?? null);
                        $accountLabel = (method_exists($caObject, 'getAccount')) ? $caObject->getAccount() : ($config['accounts_group_name'] ?? 'Default');
                        $geoTargetCache = [];

                        foreach ($breakdownPasses as $passKey) {
                            if ($shouldContinue && !$shouldContinue()) {
                                throw new Exception("Sync aborted by the orchestrator.");
                            }

                            $passStart = microtime(true);
                            try {
                                $passRows = match ($passKey) {
                                    'pmax_network' => ($api->getMetricsForLevel(
                                        customerId: $accountPlatformId,
                                        level: 'campaign',
                                        startDate: $chunk['start'],
                                        endDate: $chunk['end'],
                                        metrics: $requestedMetrics,
                                        segments: ['segments.date', 'segments.device', 'segments.ad_network_type'],
                                        where: "campaign.advertising_channel_type = 'PERFORMANCE_MAX'"
                                    ))['results'] ?? [],
                                    'pmax_placement' => (method_exists($api, 'getPerformanceMaxPlacements')
                                        ? $api->getPerformanceMaxPlacements(
                                            customerId: $accountPlatformId,
                                            startDate: $chunk['start'],
                                            endDate: $chunk['end'],
                                            metrics: ['metrics.impressions'],
                                            segments: ['segments.date']
                                        )
                                        : $api->getMetricsForLevel(
                                            customerId: $accountPlatformId,
                                            level: 'pmax_placement',
                                            startDate: $chunk['start'],
                                            endDate: $chunk['end'],
                                            metrics: ['metrics.impressions'],
                                            segments: ['segments.date']
                                        )
                                    )['results'] ?? [],
                                    'hourly' => ($api->getMetricsForLevel(
                                        customerId: $accountPlatformId,
                                        level: 'campaign',
                                        startDate: $chunk['start'],
                                        endDate: $chunk['end'],
                                        metrics: $requestedMetrics,
                                        segments: ['segments.date', 'segments.hour']
                                    ))['results'] ?? [],
                                    'conversion_action' => (method_exists($api, 'getConversionActionMetrics')
                                        ? $api->getConversionActionMetrics(
                                            customerId: $accountPlatformId,
                                            startDate: $chunk['start'],
                                            endDate: $chunk['end'],
                                            level: 'campaign',
                                            metrics: ['metrics.conversions', 'metrics.conversions_value']
                                        )
                                        : $api->getMetricsForLevel(
                                            customerId: $accountPlatformId,
                                            level: 'campaign',
                                            startDate: $chunk['start'],
                                            endDate: $chunk['end'],
                                            metrics: ['metrics.conversions', 'metrics.conversions_value'],
                                            segments: ['segments.date', 'segments.conversion_action_name', 'segments.conversion_action_category']
                                        )
                                    )['results'] ?? [],
                                    'geographic' => (function () use ($api, $accountPlatformId, $chunk, $requestedMetrics, $config): array {
                                        $toggleCfg = is_array($config['AD_ACCOUNT'] ?? null) ? $config['AD_ACCOUNT'] : [];
                                        $includeRegion = !empty($toggleCfg['geographic_include_region']) || !empty($config['sync_geographic_include_region']);
                                        $includeCity = !empty($toggleCfg['geographic_include_city']) || !empty($config['sync_geographic_include_city']);

                                        if (method_exists($api, 'getGeographicMetrics')) {
                                            return ($api->getGeographicMetrics(
                                                customerId: $accountPlatformId,
                                                startDate: $chunk['start'],
                                                endDate: $chunk['end'],
                                                metrics: $requestedMetrics,
                                                includeRegion: $includeRegion,
                                                includeCity: $includeCity
                                            ))['results'] ?? [];
                                        }

                                        $geoSegments = ['segments.date'];
                                        if ($includeRegion) {
                                            $geoSegments[] = 'segments.geo_target_region';
                                        }
                                        if ($includeCity) {
                                            $geoSegments[] = 'segments.geo_target_city';
                                        }

                                        return ($api->getMetricsForLevel(
                                            customerId: $accountPlatformId,
                                            level: 'geographic',
                                            startDate: $chunk['start'],
                                            endDate: $chunk['end'],
                                            metrics: $requestedMetrics,
                                            segments: $geoSegments
                                        ))['results'] ?? [];
                                    })(),
                                    'pmax_search_insight' => (function () use ($api, $accountPlatformId, $chunk, &$pmaxCampaignIds): array {
                                        if ($pmaxCampaignIds === null) {
                                            $pmaxCampaignIds = $this->resolvePmaxCampaignIds($api, $accountPlatformId);
                                        }
                                        if ($pmaxCampaignIds === []) {
                                            return [];
                                        }

                                        $merged = [];
                                        $dayStart = new DateTime($chunk['start']);
                                        $dayEnd = (new DateTime($chunk['end']))->modify('+1 day');
                                        $dayPeriod = new \DatePeriod($dayStart, new \DateInterval('P1D'), $dayEnd);

                                        foreach ($pmaxCampaignIds as $pmaxCampaignId) {
                                            $whereClause = "campaign_search_term_insight.campaign_id = {$pmaxCampaignId}";
                                            foreach ($dayPeriod as $dayObj) {
                                                $dayStr = $dayObj->format('Y-m-d');
                                                $res = method_exists($api, 'getCampaignSearchTermInsights')
                                                    ? $api->getCampaignSearchTermInsights(
                                                        customerId: $accountPlatformId,
                                                        startDate: $dayStr,
                                                        endDate: $dayStr,
                                                        metrics: ['metrics.clicks', 'metrics.impressions', 'metrics.conversions', 'metrics.conversions_value'],
                                                        where: $whereClause
                                                    )
                                                    : $api->getMetricsForLevel(
                                                        customerId: $accountPlatformId,
                                                        level: 'pmax_search_insight',
                                                        startDate: $dayStr,
                                                        endDate: $dayStr,
                                                        metrics: ['metrics.clicks', 'metrics.impressions', 'metrics.conversions', 'metrics.conversions_value'],
                                                        segments: [],
                                                        where: $whereClause
                                                    );

                                                foreach ($res['results'] ?? [] as $row) {
                                                    if (!isset($row['campaign']['id']) && !isset($row['campaign.id'])) {
                                                        $row['campaign']['id'] = $pmaxCampaignId;
                                                    }
                                                    if (!isset($row['segments']['date']) && !isset($row['segments.date'])) {
                                                        $row['segments']['date'] = $dayStr;
                                                    }
                                                    $merged[] = $row;
                                                }
                                            }
                                        }

                                        return $merged;
                                    })(),
                                    'pmax_asset' => (method_exists($api, 'getAssetGroupAssetMetrics')
                                        ? $api->getAssetGroupAssetMetrics(
                                            customerId: $accountPlatformId,
                                            startDate: $chunk['start'],
                                            endDate: $chunk['end'],
                                            metrics: ['metrics.impressions', 'metrics.clicks', 'metrics.conversions', 'metrics.conversions_value']
                                        )
                                        : $api->getMetricsForLevel(
                                            customerId: $accountPlatformId,
                                            level: 'pmax_asset',
                                            startDate: $chunk['start'],
                                            endDate: $chunk['end'],
                                            metrics: ['metrics.impressions', 'metrics.clicks', 'metrics.conversions', 'metrics.conversions_value'],
                                            segments: ['segments.date']
                                        )
                                    )['results'] ?? [],
                                    'audience' => ($api->getMetricsForLevel(
                                        customerId: $accountPlatformId,
                                        level: 'audience',
                                        startDate: $chunk['start'],
                                        endDate: $chunk['end'],
                                        metrics: $requestedMetrics,
                                        segments: ['segments.date'],
                                        where: $this->resolveBreakdownScopeWhere('audience', $config)
                                    ))['results'] ?? [],
                                    'demographics_age' => ($api->getMetricsForLevel(
                                        customerId: $accountPlatformId,
                                        level: 'demographics_age',
                                        startDate: $chunk['start'],
                                        endDate: $chunk['end'],
                                        metrics: $requestedMetrics,
                                        segments: ['segments.date'],
                                        where: $this->resolveBreakdownScopeWhere('demographics_age', $config)
                                    ))['results'] ?? [],
                                    'demographics_gender' => ($api->getMetricsForLevel(
                                        customerId: $accountPlatformId,
                                        level: 'demographics_gender',
                                        startDate: $chunk['start'],
                                        endDate: $chunk['end'],
                                        metrics: $requestedMetrics,
                                        segments: ['segments.date'],
                                        where: $this->resolveBreakdownScopeWhere('demographics_gender', $config)
                                    ))['results'] ?? [],
                                    'demographics_income' => ($api->getMetricsForLevel(
                                        customerId: $accountPlatformId,
                                        level: 'demographics_income',
                                        startDate: $chunk['start'],
                                        endDate: $chunk['end'],
                                        metrics: $requestedMetrics,
                                        segments: ['segments.date'],
                                        where: $this->resolveBreakdownScopeWhere('demographics_income', $config)
                                    ))['results'] ?? [],
                                    'demographics_parental' => ($api->getMetricsForLevel(
                                        customerId: $accountPlatformId,
                                        level: 'demographics_parental',
                                        startDate: $chunk['start'],
                                        endDate: $chunk['end'],
                                        metrics: $requestedMetrics,
                                        segments: ['segments.date'],
                                        where: $this->resolveBreakdownScopeWhere('demographics_parental', $config)
                                    ))['results'] ?? [],
                                    'keyword' => ($api->getMetricsForLevel(
                                        customerId: $accountPlatformId,
                                        level: 'keyword',
                                        startDate: $chunk['start'],
                                        endDate: $chunk['end'],
                                        metrics: $requestedMetrics,
                                        segments: ['segments.date'],
                                        where: "campaign.advertising_channel_type != 'PERFORMANCE_MAX'"
                                    ))['results'] ?? [],
                                    'shopping_product' => ($api->getMetricsForLevel(
                                        customerId: $accountPlatformId,
                                        level: 'shopping_product',
                                        startDate: $chunk['start'],
                                        endDate: $chunk['end'],
                                        metrics: $requestedMetrics,
                                        segments: ['segments.date'],
                                        where: $this->resolveBreakdownScopeWhere('shopping_product', $config)
                                    ))['results'] ?? [],
                                    'landing_page' => ($api->getMetricsForLevel(
                                        customerId: $accountPlatformId,
                                        level: 'landing_page',
                                        startDate: $chunk['start'],
                                        endDate: $chunk['end'],
                                        metrics: $requestedMetrics,
                                        segments: ['segments.date'],
                                        where: $this->resolveBreakdownScopeWhere('landing_page', $config)
                                    ))['results'] ?? [],
                                    'network' => ($api->getMetricsForLevel(
                                        customerId: $accountPlatformId,
                                        level: 'campaign',
                                        startDate: $chunk['start'],
                                        endDate: $chunk['end'],
                                        metrics: $requestedMetrics,
                                        segments: ['segments.date', 'segments.ad_network_type'],
                                        where: "campaign.advertising_channel_type != 'PERFORMANCE_MAX'"
                                    ))['results'] ?? [],
                                    'placement' => ($api->getMetricsForLevel(
                                        customerId: $accountPlatformId,
                                        level: 'placement',
                                        startDate: $chunk['start'],
                                        endDate: $chunk['end'],
                                        metrics: $requestedMetrics,
                                        segments: ['segments.date'],
                                        where: "campaign.advertising_channel_type != 'PERFORMANCE_MAX'"
                                    ))['results'] ?? [],
                                    'campaign_asset' => ($api->getMetricsForLevel(
                                        customerId: $accountPlatformId,
                                        level: 'campaign_asset',
                                        startDate: $chunk['start'],
                                        endDate: $chunk['end'],
                                        metrics: ['metrics.impressions', 'metrics.clicks', 'metrics.conversions', 'metrics.conversions_value'],
                                        segments: ['segments.date'],
                                        where: "campaign.advertising_channel_type != 'PERFORMANCE_MAX'"
                                    ))['results'] ?? [],
                                    default => [],
                                };

                                if (!empty($passRows)) {
                                    $geoMapForPass = [];
                                    if ($passKey === 'geographic') {
                                        $geoMapForPass = $this->resolveGeoTargetsForRows($api, $accountPlatformId, $passRows, $geoTargetCache);
                                    }

                                    $passCollection = GoogleAdsMetricConvert::metrics(
                                        rows: $passRows,
                                        channeledAccount: $caObject ?? $accountPlatformId,
                                        level: $passKey,
                                        logger: $this->logger,
                                        account: $accountLabel,
                                        currency: $accountCurrency,
                                        geoTargetMap: $geoMapForPass
                                    );

                                    if ($this->dataProcessor && $passCollection->count() > 0) {
                                        $this->validateHierarchicalIntegrity(collection: $passCollection, type: \Anibalealvarezs\ApiDriverCore\Enums\HierarchyType::MARKETING);

                                        $result = ($this->dataProcessor)($passCollection, $this->logger);
                                        $metricsCount = $result['metrics'] ?? $passCollection->count();
                                        $processedRows = $result['rows'] ?? count($passRows);
                                        $duplicates = $result['duplicates'] ?? 0;

                                        $totalStats['metrics'] += $metricsCount;
                                        $totalStats['rows'] += $processedRows;
                                        $totalStats['duplicates'] += $duplicates;

                                        $elapsedMs = (int)round((microtime(true) - $passStart) * 1000);
                                        $this->logger?->info("<<< EXITO: Google Ads pass [$passKey] sincronizado para Customer: $accountPlatformId ({$chunk['start']} a {$chunk['end']}). Métricas: $metricsCount | Filas: $processedRows | Duración: {$elapsedMs}ms");
                                    }
                                }
                            } catch (Exception $bpe) {
                                if (str_contains($bpe->getMessage(), 'Sync aborted') || $bpe instanceof \Anibalealvarezs\ApiSkeleton\Classes\Exceptions\PermanentAuthenticationException) {
                                    throw $bpe;
                                }
                                $elapsedMs = (int)round((microtime(true) - $passStart) * 1000);
                                $this->logger?->warning("Could not sync Google Ads breakdown pass [$passKey] for Customer $accountPlatformId ({$elapsedMs}ms): " . $bpe->getMessage());
                            }
                        }
                    }

                    $consecutiveFailures = 0;
                } catch (Exception $e) {
                    if (str_contains($e->getMessage(), 'Sync aborted')) {
                        throw $e;
                    }
                    if ($e instanceof \Anibalealvarezs\ApiSkeleton\Classes\Exceptions\PermanentAuthenticationException) {
                        throw $e;
                    }
                    $this->logger?->error("Unhandled error syncing Google Ads Account $accountPlatformId: " . $e->getMessage());
                    $consecutiveFailures++;
                    if ($consecutiveFailures >= $maxConsecutiveFailures) {
                        throw new Exception("Terminating Google Ads sync due to $consecutiveFailures consecutive unhandled failures.");
                    }
                }
            }

            return new Response(json_encode(['status' => 'success', 'data' => $totalStats]), 200, ['Content-Type' => 'application/json']);
        }

        private function resolveLevelsToFetch(array $accCfg, array $config): array
        {
            $toggleConfig = is_array($config['AD_ACCOUNT'] ?? null) ? $config['AD_ACCOUNT'] : [];

            $levels = [];
            if (!empty($toggleConfig['campaign_metrics']) || !empty($config['sync_campaign_metrics'])) {
                $levels[] = 'campaign';
            }
            if (!empty($toggleConfig['adgroup_metrics']) || !empty($config['sync_adgroup_metrics'])) {
                $levels[] = 'ad_group';
            }
            if (!empty($toggleConfig['ad_metrics']) || !empty($config['sync_ad_metrics'])) {
                $levels[] = 'ad';
            }
            if (!empty($toggleConfig['search_term_metrics']) || !empty($toggleConfig['search_terms']) || !empty($config['sync_search_term_metrics']) || !empty($config['sync_search_terms'])) {
                $levels[] = 'search_term';
            }
            if (!empty($toggleConfig['ad_account_metrics']) || !empty($config['sync_ad_account_metrics']) || empty($levels)) {
                $levels[] = 'account';
            }

            return array_unique($levels);
        }

        /**
         * Resolves isolated breakdown passes (report_pass) to execute per date chunk.
         *
         * @param array $accCfg
         * @param array $config
         * @param array $levelsToFetch
         * @return array<int, string>
         */
        private function resolveBreakdownPassesToFetch(array $accCfg, array $config, array $levelsToFetch): array
        {
            $toggleConfig = is_array($config['AD_ACCOUNT'] ?? null) ? $config['AD_ACCOUNT'] : [];
            $passes = [];

            // Support two-scope multi-select breakdown configuration (PMax & Non-PMax)
            $hasScopedConfig = isset($config['pmax_breakdowns']) || isset($config['non_pmax_breakdowns'])
                || isset($toggleConfig['pmax_breakdowns']) || isset($toggleConfig['non_pmax_breakdowns']);

            if ($hasScopedConfig) {
                $pmaxEnabled = filter_var($toggleConfig['pmax_enabled'] ?? $config['pmax_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
                $nonPmaxEnabled = filter_var($toggleConfig['non_pmax_enabled'] ?? $config['non_pmax_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);

                $pmaxList = $pmaxEnabled ? (array)($toggleConfig['pmax_breakdowns'] ?? $config['pmax_breakdowns'] ?? []) : [];
                $nonPmaxList = $nonPmaxEnabled ? (array)($toggleConfig['non_pmax_breakdowns'] ?? $config['non_pmax_breakdowns'] ?? []) : [];

                $selected = array_values(array_unique(array_merge($pmaxList, $nonPmaxList)));
                $validPasses = [
                    'pmax_network', 'pmax_placement', 'pmax_search_insight', 'pmax_asset',
                    'hourly', 'conversion_action', 'geographic',
                    'audience', 'demographics_age', 'demographics_gender', 'demographics_income', 'demographics_parental',
                    'keyword', 'shopping_product', 'landing_page', 'network', 'placement', 'campaign_asset',
                ];

                foreach ($selected as $key) {
                    if (in_array($key, $validPasses, true)) {
                        $passes[] = $key;
                    }
                }

                return array_values(array_unique($passes));
            }

            if (!empty($toggleConfig['pmax_network_metrics']) || !empty($config['sync_pmax_network_metrics'])) {
                $passes[] = 'pmax_network';
            }

            if (!empty($toggleConfig['pmax_placement_metrics']) || !empty($config['sync_pmax_placement_metrics'])) {
                $passes[] = 'pmax_placement';
            }

            if (!empty($toggleConfig['hourly_metrics']) || !empty($config['sync_hourly_metrics'])) {
                $passes[] = 'hourly';
            }

            if (!empty($toggleConfig['conversion_action_metrics']) || !empty($config['sync_conversion_action_metrics'])) {
                $passes[] = 'conversion_action';
            }

            if (!empty($toggleConfig['geographic_metrics']) || !empty($config['sync_geographic_metrics'])) {
                $passes[] = 'geographic';
            }

            if (!empty($toggleConfig['pmax_search_insight']) || !empty($config['sync_pmax_search_insight'])) {
                $passes[] = 'pmax_search_insight';
            }

            if (!empty($toggleConfig['pmax_asset']) || !empty($config['sync_pmax_asset'])) {
                $passes[] = 'pmax_asset';
            }

            foreach ([
                'audience' => 'audience_metrics',
                'demographics_age' => 'demographics_age_metrics',
                'demographics_gender' => 'demographics_gender_metrics',
                'demographics_income' => 'demographics_income_metrics',
                'demographics_parental' => 'demographics_parental_metrics',
                'keyword' => 'keyword_metrics',
                'shopping_product' => 'shopping_product_metrics',
                'landing_page' => 'landing_page_metrics',
                'network' => 'network_metrics',
                'placement' => 'placement_metrics',
                'campaign_asset' => 'campaign_asset_metrics',
            ] as $passKey => $toggleKey) {
                if (!empty($toggleConfig[$toggleKey]) || !empty($config['sync_' . $toggleKey])) {
                    $passes[] = $passKey;
                }
            }

            return array_values(array_unique($passes));
        }

        private function resolveBreakdownScopeWhere(string $passKey, array $config): string
        {
            $toggleConfig = is_array($config['AD_ACCOUNT'] ?? null) ? $config['AD_ACCOUNT'] : [];
            $hasScopedConfig = isset($config['pmax_breakdowns']) || isset($config['non_pmax_breakdowns'])
                || isset($toggleConfig['pmax_breakdowns']) || isset($toggleConfig['non_pmax_breakdowns']);

            if (!$hasScopedConfig) {
                return '';
            }

            $pmaxEnabled = filter_var($toggleConfig['pmax_enabled'] ?? $config['pmax_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $nonPmaxEnabled = filter_var($toggleConfig['non_pmax_enabled'] ?? $config['non_pmax_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);

            $inPmax = $pmaxEnabled && in_array($passKey, (array)($toggleConfig['pmax_breakdowns'] ?? $config['pmax_breakdowns'] ?? []), true);
            $inNonPmax = $nonPmaxEnabled && in_array($passKey, (array)($toggleConfig['non_pmax_breakdowns'] ?? $config['non_pmax_breakdowns'] ?? []), true);

            if ($inPmax && !$inNonPmax) {
                return "campaign.advertising_channel_type = 'PERFORMANCE_MAX'";
            }
            if ($inNonPmax && !$inPmax) {
                return "campaign.advertising_channel_type != 'PERFORMANCE_MAX'";
            }

            return '';
        }

        /**
         * Resolves Performance Max campaign IDs for an account (required by GAQL v26
         * campaign_search_term_insight, which mandates a single campaign_id filter per query).
         *
         * @param GoogleAdsApi $api
         * @param string $customerId
         * @return array<int, string>
         */
        private function resolvePmaxCampaignIds(GoogleAdsApi $api, string $customerId): array
        {
            if (!method_exists($api, 'getCampaigns')) {
                return [];
            }

            try {
                $response = $api->getCampaigns($customerId);
            } catch (\Throwable $e) {
                $this->logger?->warning("Could not resolve PMax campaign IDs for Customer {$customerId}: " . $e->getMessage());
                return [];
            }

            $ids = [];
            foreach ($response['results'] ?? [] as $row) {
                $campaign = $row['campaign'] ?? [];
                $channelType = strtoupper((string)($campaign['advertisingChannelType'] ?? $campaign['advertising_channel_type'] ?? ''));
                $id = preg_replace('/[^0-9]/', '', (string)($campaign['id'] ?? ''));
                if ($id !== '' && ($channelType === 'PERFORMANCE_MAX' || $channelType === '')) {
                    $ids[$id] = $id;
                }
            }

            return array_values($ids);
        }

        /**
         * Resolves geo target constants referenced by geographic_view rows with per-sync in-memory caching.
         *
         * @param GoogleAdsApi $api
         * @param string $customerId
         * @param array<int, array<string, mixed>> $rows
         * @param array<string, array<string, string>> $cache
         * @return array<string, array<string, string>>
         */
        private function resolveGeoTargetsForRows(GoogleAdsApi $api, string $customerId, array $rows, array &$cache): array
        {
            if (!method_exists($api, 'resolveGeoTargetConstants')) {
                return $cache;
            }

            $missing = [];
            foreach ($rows as $row) {
                $gv = $row['geographicView'] ?? $row['geographic_view'] ?? [];
                $countryCrit = (string)($gv['countryCriterionId'] ?? $gv['country_criterion_id'] ?? '');
                if ($countryCrit !== '' && !isset($cache[$countryCrit]) && !isset($cache["geoTargetConstants/{$countryCrit}"])) {
                    $missing[] = $countryCrit;
                }
                $seg = $row['segments'] ?? [];
                foreach (['geoTargetRegion', 'geo_target_region', 'geoTargetCity', 'geo_target_city'] as $k) {
                    $val = (string)($seg[$k] ?? '');
                    if ($val !== '' && !isset($cache[$val])) {
                        $missing[] = $val;
                    }
                }
            }

            if ($missing !== []) {
                try {
                    $resolved = $api->resolveGeoTargetConstants($customerId, array_values(array_unique($missing)));
                    foreach ($resolved as $k => $v) {
                        $cache[$k] = $v;
                    }
                } catch (Exception $e) {
                    $this->logger?->warning("Failed to resolve Google Ads geo_target_constant batch for Customer $customerId: " . $e->getMessage());
                }
            }

            return $cache;
        }

        public function syncMetrics(\DateTime $startDate, \DateTime $endDate, array $config = [], ?callable $shouldContinue = null, ?callable $identityMapper = null): Response
        {
            return $this->sync($startDate, $endDate, $config, $shouldContinue, $identityMapper);
        }

        public function getConfigSchema(): array
        {
            return [
                'global'     => [
                    'enabled'             => false,
                    'max_workers'         => self::DEFAULT_MAX_WORKERS,
                    'cache_history_range' => '2 years',
                    'cache_aggregations'  => false,
                    'metrics_strategy'    => 'default',
                ],
                'AD_ACCOUNT' => [
                    'ad_account_metrics'     => false,
                    'campaigns'              => true,
                    'campaign_metrics'       => false,
                    'adgroups'               => true,
                    'adgroup_metrics'        => false,
                    'ads'                    => true,
                    'ad_metrics'             => true,
                    'search_term_metrics'    => false,
                    'pmax_network_metrics'      => true,
                    'pmax_placement_metrics'    => true,
                    'hourly_metrics'            => false,
                    'conversion_action_metrics' => true,
                    'geographic_metrics'        => false,
                    'geographic_include_region' => false,
                    'geographic_include_city'   => false,
                    'pmax_search_insight'       => false,
                    'pmax_asset'                => false,
                    'asset_groups'              => true,
                ],
                'entity'     => [
                    'id'                   => '',
                    'name'                 => '',
                    'enabled'              => true,
                    'exclude_from_caching' => false,
                    'lost_access'          => false,
                ],
                'metrics'    => [
                    'spend'               => ['enabled' => false, 'format' => 'currency', 'precision' => 2],
                    'clicks'              => ['enabled' => false, 'format' => 'number', 'precision' => 0],
                    'impressions'         => ['enabled' => false, 'format' => 'number', 'precision' => 0],
                    'conversions'         => ['enabled' => false, 'format' => 'number', 'precision' => 2],
                    'conversions_value'   => ['enabled' => false, 'format' => 'currency', 'precision' => 2],
                    'cost_per_conversion' => ['enabled' => false, 'format' => 'currency', 'precision' => 2, 'sparkline_direction' => 'inverted'],
                ]
            ];
        }

        public function validateConfig(array $config): array
        {
            $config = ConfigSchemaRegistryService::hydrate(
                $this->getChannel(),
                'global',
                $config,
                $this->getConfigSchema()
            );

            $envOverrides = $this->getEnvMapping();
            $mapping = $envOverrides[$this->getChannel()] ?? $envOverrides;

            foreach ($mapping as $envKey => $configPath) {
                $val = getenv($envKey);
                if ($val !== false && $val !== '') {
                    $config[$configPath] = $val;
                }
            }

            return $config;
        }

        public function prepareUiConfig(array $channelConfig): array
        {
            $ui = [
                'gads_enabled'             => $channelConfig['enabled'] ?? false,
                'gads_granular_sync'       => $channelConfig['granular_sync'] ?? false,
                'gads_cache_history_range' => $channelConfig['cache_history_range'] ?? '2 years',
                'gads_cron_recent_hour'    => $channelConfig['cron_recent_hour'] ?? 5,
                'gads_cron_recent_minute'  => $channelConfig['cron_recent_minute'] ?? 30,
                'gads_max_workers'         => (int)($channelConfig['max_workers'] ?? self::DEFAULT_MAX_WORKERS),
                'gads_ad_accounts'         => $channelConfig['ad_accounts'] ?? [],
            ];
            return $ui;
        }

        public function initializeEntities(array $config = []): array
        {
            return ['initialized' => 0, 'skipped' => 0];
        }

        public static function getInstanceRules(): array
        {
            return [
                'history_months'     => 24,
                'entities_sync'      => 'entities',
                'recent_cron_hour'   => 5,
                'recent_cron_minute' => 30,
            ];
        }

        public function getConfigurationJs(): string
        {
            $file = __DIR__ . '/js/GoogleAdsConfigHandler.js';
            if (file_exists($file)) {
                return file_get_contents($file);
            }
            return "";
        }

        public function seedDemoData(\Anibalealvarezs\ApiDriverCore\Interfaces\SeederInterface $seeder, array $config = []): void
        {
            // Placeholder
        }

        public function boot(): void
        {
        }

        public static function getAssetPatterns(): array
        {
            return [
                'google_ads_account' => [
                    'category'          => AssetCategory::IDENTITY,
                    'key'               => 'ad_accounts',
                    'channeled_account' => [
                        'platform_id'             => [
                            'type' => 'raw',
                            'key'  => 'id'
                        ],
                        'platform_created_at_key' => 'created_at',
                        'name_key'                => 'name',
                        'type'                    => 'google_ads_account',
                        'data_key'                => 'data'
                    ]
                ]
            ];
        }

        public static function getChanneledAccounts(array $asset): array
        {
            return [
                [
                    'platformId'        => self::getPlatformId($asset, AssetCategory::IDENTITY, 'google_ads_account'),
                    'platformCreatedAt' => '',
                    'name'              => $asset['name'] ?? '',
                    'type'              => 'google_ads_account',
                    'enabled'           => filter_var($asset['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
                    'data'              => $asset['data'] ?? []
                ]
            ];
        }

        public static function getPlatformId(array $asset, AssetCategory $category, string $context): string
        {
            return (string)($asset['id'] ?? '');
        }

        public static function getCanonicalId(array $asset, AssetCategory $category, string $context): string
        {
            return self::getPlatformId($asset, $category, $context);
        }

        public function getCleanHostname(string $hostname): string
        {
            return parse_url($hostname, PHP_URL_HOST) ?: $hostname;
        }

        public function getCleanId(string $id): string
        {
            return FieldsNormalizerHelper::getCleanString($id);
        }

        public static function getPageTypes(): array
        {
            return ['google_ads_account' => 'Google Ads Account'];
        }

        public static function getAccountTypes(): array
        {
            return ['google_ads_account' => 'Google Ads Account'];
        }

        public static function getEntityPaths(): array
        {
            return [];
        }

        public static function getChanneledAccountPlatformId(array $asset, ?string $key = null): string
        {
            return (string)($asset['id'] ?? '');
        }

        public static function getChanneledAccountPlatformCreatedAt(array $asset, ?string $key = null): string
        {
            return '';
        }

        public static function getChanneledAccountName(array $asset, ?string $key = null): string
        {
            return (string)($asset['name'] ?? '');
        }

        public static function getChanneledAccountType(): string
        {
            return 'google_ads_account';
        }

        public static function getChanneledAccountData(array $asset, ?string $key = null): array
        {
            return $asset['data'] ?? [];
        }
    }
