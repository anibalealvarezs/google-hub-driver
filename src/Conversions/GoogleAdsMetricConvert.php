<?php

    declare(strict_types=1);

    namespace Anibalealvarezs\GoogleHubDriver\Conversions;

    use Anibalealvarezs\ApiDriverCore\Conversions\UniversalMetricConverter;
    use Doctrine\Common\Collections\ArrayCollection;
    use Psr\Log\LoggerInterface;

    /**
     * GoogleAdsMetricConvert
     *
     * Standardizes Google Ads insights data into APIs Hub metric objects.
     */
    class GoogleAdsMetricConvert
    {
        private const array METADATA_FIELDS = ['conversions_value', 'cost_per_conversion'];

        /**
         * Converts Google Ads Customer/Account API rows into metrics.
         */
        public static function customerMetrics(
            array              $rows,
            ?LoggerInterface   $logger = null,
            object|string|null $channeledAccount = null,
            object|string|null $period = 'daily',
            array              $metricsToProcess = [],
            ?string            $customFields = null,
            object|string|null $account = null,
            ?string            $currency = null,
        ): ArrayCollection
        {
            $defaultMetrics = ['spend', 'impressions', 'clicks', 'conversions', 'conversion_value'];
            $metricsList = !empty($metricsToProcess) ? $metricsToProcess : ($customFields ? explode(',', $customFields) : $defaultMetrics);
            $periodValue = is_object($period) && isset($period->value) ? $period->value : (string)$period;
            $channeledAccountId = is_object($channeledAccount) ? (method_exists($channeledAccount, 'getId') ? $channeledAccount->getId() : (string)$channeledAccount) : (string)$channeledAccount;
            $channeledPlatformId = is_object($channeledAccount) ? (method_exists($channeledAccount, 'getPlatformId') ? $channeledAccount->getPlatformId() : (string)$channeledAccount) : (string)$channeledAccount;

            $rows = self::preprocessRows($rows);

            return UniversalMetricConverter::convert($rows, [
                'channel'              => 'google_ads',
                'period'               => $periodValue,
                'platform_id_field'    => 'customer.id',
                'date_field'           => 'segments.date',
                'metrics'              => array_combine($metricsList, $metricsList),
                'dimensions'           => ['segments.device'],
                'metadata_fields'      => self::METADATA_FIELDS,
                'context'              => UniversalMetricConverter::getUniversalContext([
                    'account'            => $account,
                    'channeledAccount'   => $channeledAccount,
                    'channeledAccountId' => $channeledAccountId,
                    'level'              => 'account',
                    'currency'           => $currency,
                    'sourceCurrency'     => $currency,
                ]),
                'row_key_fields'       => [],
                'fallback_platform_id' => $channeledPlatformId
            ], $logger);
        }

        /**
         * Converts Google Ads Campaign API rows into metrics.
         */
        public static function campaignMetrics(
            array              $rows,
            ?LoggerInterface   $logger = null,
            object|string|null $channeledAccount = null,
            object|string|null $campaign = null,
            object|string|null $channeledCampaign = null,
            object|string|null $period = 'daily',
            array              $metricsToProcess = [],
            ?string            $customFields = null,
            object|string|null $account = null,
        ): ArrayCollection
        {
            $defaultMetrics = ['spend', 'impressions', 'clicks', 'conversions', 'conversion_value'];
            $metricsList = !empty($metricsToProcess) ? $metricsToProcess : ($customFields ? explode(',', $customFields) : $defaultMetrics);

            $channeledAccountId = is_object($channeledAccount) ? (method_exists($channeledAccount, 'getId') ? $channeledAccount->getId() : (string)$channeledAccount) : (string)$channeledAccount;
            $channeledCampaignId = is_object($channeledCampaign) ? (method_exists($channeledCampaign, 'getPlatformId') ? $channeledCampaign->getPlatformId() : (string)$channeledCampaign) : (string)$channeledCampaign;
            $periodValue = is_object($period) && isset($period->value) ? $period->value : (string)$period;

            $rows = self::preprocessRows($rows);

            return UniversalMetricConverter::convert($rows, [
                'channel'              => 'google_ads',
                'period'               => $periodValue,
                'platform_id_field'    => 'campaign.id',
                'date_field'           => 'segments.date',
                'metrics'              => array_combine($metricsList, $metricsList),
                'dimensions'           => ['segments.device', 'campaign.advertising_channel_type'],
                'metadata_fields'      => self::METADATA_FIELDS,
                'context'              => UniversalMetricConverter::getUniversalContext([
                    'account'            => $account,
                    'channeledAccount'   => $channeledAccount,
                    'channeledAccountId' => $channeledAccountId,
                    'campaign'           => $campaign,
                    'channeledCampaign'  => $channeledCampaign,
                    'level'              => 'campaign',
                ]),
                'row_key_fields'       => [
                    'campaign.id' => ['campaign', 'channeledCampaign'],
                ],
                'row_entity_fields'    => [
                    'campaign.id' => 'channeledCampaign',
                ],
                'fallback_platform_id' => $channeledCampaignId
            ], $logger);
        }

        /**
         * Converts Google Ads AdGroup API rows into metrics.
         */
        public static function adGroupMetrics(
            array              $rows,
            ?LoggerInterface   $logger = null,
            object|string|null $channeledAccount = null,
            object|string|null $campaign = null,
            object|string|null $channeledCampaign = null,
            object|string|null $channeledAdGroup = null,
            object|string|null $period = 'daily',
            array              $metricsToProcess = [],
            ?string            $customFields = null,
            object|string|null $account = null,
        ): ArrayCollection
        {
            $defaultMetrics = ['spend', 'impressions', 'clicks', 'conversions', 'conversion_value'];
            $metricsList = !empty($metricsToProcess) ? $metricsToProcess : ($customFields ? explode(',', $customFields) : $defaultMetrics);

            $channeledAccountId = is_object($channeledAccount) ? (method_exists($channeledAccount, 'getId') ? $channeledAccount->getId() : (string)$channeledAccount) : (string)$channeledAccount;
            $channeledAdGroupId = is_object($channeledAdGroup) ? (method_exists($channeledAdGroup, 'getPlatformId') ? $channeledAdGroup->getPlatformId() : (string)$channeledAdGroup) : (string)$channeledAdGroup;
            $periodValue = is_object($period) && isset($period->value) ? $period->value : (string)$period;

            $rows = self::preprocessRows($rows);

            return UniversalMetricConverter::convert($rows, [
                'channel'              => 'google_ads',
                'period'               => $periodValue,
                'platform_id_field'    => 'ad_group.id',
                'date_field'           => 'segments.date',
                'metrics'              => array_combine($metricsList, $metricsList),
                'dimensions'           => ['segments.device'],
                'metadata_fields'      => self::METADATA_FIELDS,
                'context'              => UniversalMetricConverter::getUniversalContext([
                    'account'            => $account,
                    'channeledAccount'   => $channeledAccount,
                    'channeledAccountId' => $channeledAccountId,
                    'campaign'           => $campaign,
                    'channeledCampaign'  => $channeledCampaign,
                    'channeledAdGroup'   => $channeledAdGroup,
                    'level'              => 'ad_group',
                ]),
                'row_key_fields'       => [
                    'campaign.id' => ['campaign', 'channeledCampaign'],
                    'ad_group.id' => ['channeledAdGroup'],
                ],
                'row_entity_fields'    => [
                    'campaign.id' => 'channeledCampaign',
                    'ad_group.id' => 'channeledAdGroup',
                ],
                'fallback_platform_id' => $channeledAdGroupId
            ], $logger);
        }

        /**
         * Converts Google Ads Ad API rows into metrics.
         */
        public static function adMetrics(
            array              $rows,
            ?LoggerInterface   $logger = null,
            object|string|null $channeledAccount = null,
            object|string|null $campaign = null,
            object|string|null $channeledCampaign = null,
            object|string|null $channeledAdGroup = null,
            object|string|null $channeledAd = null,
            object|string|null $period = 'daily',
            array              $metricsToProcess = [],
            ?string            $customFields = null,
            object|string|null $account = null,
        ): ArrayCollection
        {
            $defaultMetrics = ['spend', 'impressions', 'clicks', 'conversions', 'conversion_value'];
            $metricsList = !empty($metricsToProcess) ? $metricsToProcess : ($customFields ? explode(',', $customFields) : $defaultMetrics);

            $channeledAccountId = is_object($channeledAccount) ? (method_exists($channeledAccount, 'getId') ? $channeledAccount->getId() : (string)$channeledAccount) : (string)$channeledAccount;
            $channeledAdId = is_object($channeledAd) ? (method_exists($channeledAd, 'getPlatformId') ? $channeledAd->getPlatformId() : (string)$channeledAd) : (string)$channeledAd;
            $periodValue = is_object($period) && isset($period->value) ? $period->value : (string)$period;

            $rows = self::preprocessRows($rows);

            return UniversalMetricConverter::convert($rows, [
                'channel'              => 'google_ads',
                'period'               => $periodValue,
                'platform_id_field'    => 'ad_group_ad.ad.id',
                'date_field'           => 'segments.date',
                'metrics'              => array_combine($metricsList, $metricsList),
                'dimensions'           => ['segments.device', 'campaign.advertising_channel_type'],
                'metadata_fields'      => self::METADATA_FIELDS,
                'context'              => UniversalMetricConverter::getUniversalContext([
                    'account'            => $account,
                    'channeledAccount'   => $channeledAccount,
                    'channeledAccountId' => $channeledAccountId,
                    'campaign'           => $campaign,
                    'channeledCampaign'  => $channeledCampaign,
                    'channeledAdGroup'   => $channeledAdGroup,
                    'channeledAd'        => $channeledAd,
                    'level'              => 'ad',
                ]),
                'row_key_fields'       => [
                    'campaign.id'       => ['campaign', 'channeledCampaign'],
                    'ad_group.id'       => ['channeledAdGroup'],
                    'ad_group_ad.ad.id' => ['channeledAd'],
                ],
                'row_entity_fields'    => [
                    'campaign.id'       => 'channeledCampaign',
                    'ad_group.id'       => 'channeledAdGroup',
                    'ad_group_ad.ad.id' => 'channeledAd',
                ],
                'fallback_platform_id' => $channeledAdId
            ], $logger);
        }

        /**
         * Converts Google Ads Search Term API rows into metrics.
         */
        public static function searchTermMetrics(
            array              $rows,
            ?LoggerInterface   $logger = null,
            object|string|null $channeledAccount = null,
            object|string|null $campaign = null,
            object|string|null $channeledCampaign = null,
            object|string|null $channeledAdGroup = null,
            object|string|null $period = 'daily',
            array              $metricsToProcess = [],
            ?string            $customFields = null,
            object|string|null $account = null,
        ): ArrayCollection
        {
            $defaultMetrics = ['spend', 'impressions', 'clicks', 'conversions', 'conversion_value'];
            $metricsList = !empty($metricsToProcess) ? $metricsToProcess : ($customFields ? explode(',', $customFields) : $defaultMetrics);

            $channeledAccountId = is_object($channeledAccount) ? (method_exists($channeledAccount, 'getId') ? $channeledAccount->getId() : (string)$channeledAccount) : (string)$channeledAccount;
            $periodValue = is_object($period) && isset($period->value) ? $period->value : (string)$period;

            $rows = self::preprocessRows($rows);

            return UniversalMetricConverter::convert($rows, [
                'channel'              => 'google_ads',
                'period'               => $periodValue,
                'platform_id_field'    => 'search_term_view.search_term',
                'date_field'           => 'segments.date',
                'metrics'              => array_combine($metricsList, $metricsList),
                'dimensions'           => ['segments.device', 'search_term_view.status'],
                'metadata_fields'      => self::METADATA_FIELDS,
                'context'              => UniversalMetricConverter::getUniversalContext([
                    'account'            => $account,
                    'channeledAccount'   => $channeledAccount,
                    'channeledAccountId' => $channeledAccountId,
                    'campaign'           => $campaign,
                    'channeledCampaign'  => $channeledCampaign,
                    'channeledAdGroup'   => $channeledAdGroup,
                    'level'              => 'query',
                ]),
                'row_key_fields'       => [
                    'campaign.id'                 => ['campaign', 'channeledCampaign'],
                    'ad_group.id'                 => ['channeledAdGroup'],
                    'search_term_view.search_term' => ['query'],
                ],
                'row_entity_fields'    => [
                    'campaign.id'                 => 'channeledCampaign',
                    'ad_group.id'                 => 'channeledAdGroup',
                    'search_term_view.search_term' => 'query',
                ],
                'fallback_platform_id' => 'search_term'
            ], $logger);
        }

        /**
         * Converts Google Ads PMax Network breakdown rows (segments.ad_network_type) into metrics.
         * Tagged with report_pass='pmax_network' to isolate from base campaign totals.
         */
        public static function pmaxNetworkMetrics(
            array              $rows,
            ?LoggerInterface   $logger = null,
            object|string|null $channeledAccount = null,
            object|string|null $campaign = null,
            object|string|null $channeledCampaign = null,
            object|string|null $period = 'daily',
            array              $metricsToProcess = [],
            ?string            $customFields = null,
            object|string|null $account = null,
            ?string            $currency = null,
        ): ArrayCollection
        {
            $defaultMetrics = ['spend', 'impressions', 'clicks', 'conversions', 'conversion_value'];
            $metricsList = !empty($metricsToProcess) ? $metricsToProcess : ($customFields ? explode(',', $customFields) : $defaultMetrics);

            $channeledAccountId = is_object($channeledAccount) ? (method_exists($channeledAccount, 'getId') ? $channeledAccount->getId() : (string)$channeledAccount) : (string)$channeledAccount;
            $channeledCampaignId = is_object($channeledCampaign) ? (method_exists($channeledCampaign, 'getPlatformId') ? $channeledCampaign->getPlatformId() : (string)$channeledCampaign) : (string)$channeledCampaign;
            $periodValue = is_object($period) && isset($period->value) ? $period->value : (string)$period;

            $rows = self::tagReportPass(self::preprocessRows($rows), 'pmax_network');

            return UniversalMetricConverter::convert($rows, [
                'channel'              => 'google_ads',
                'period'               => $periodValue,
                'platform_id_field'    => 'campaign.id',
                'date_field'           => 'segments.date',
                'metrics'              => array_combine($metricsList, $metricsList),
                'dimensions'           => ['report_pass', 'segments.device', 'campaign.advertising_channel_type', 'ad_network_type'],
                'metadata_fields'      => self::METADATA_FIELDS,
                'context'              => UniversalMetricConverter::getUniversalContext([
                    'account'            => $account,
                    'channeledAccount'   => $channeledAccount,
                    'channeledAccountId' => $channeledAccountId,
                    'campaign'           => $campaign,
                    'channeledCampaign'  => $channeledCampaign,
                    'level'              => 'campaign',
                    'currency'           => $currency,
                    'sourceCurrency'     => $currency,
                ]),
                'row_key_fields'       => [
                    'campaign.id' => ['campaign', 'channeledCampaign'],
                ],
                'row_entity_fields'    => [
                    'campaign.id' => 'channeledCampaign',
                ],
                'fallback_platform_id' => $channeledCampaignId
            ], $logger);
        }

        /**
         * Converts Google Ads performance_max_placement_view rows into metrics.
         * Only ingests impressions (GAQL restriction ADS-06/ADS-09).
         * Tagged with report_pass='pmax_placement' to isolate from base campaign totals.
         */
        public static function pmaxPlacementMetrics(
            array              $rows,
            ?LoggerInterface   $logger = null,
            object|string|null $channeledAccount = null,
            object|string|null $campaign = null,
            object|string|null $channeledCampaign = null,
            object|string|null $period = 'daily',
            object|string|null $account = null,
            ?string            $currency = null,
        ): ArrayCollection
        {
            $channeledAccountId = is_object($channeledAccount) ? (method_exists($channeledAccount, 'getId') ? $channeledAccount->getId() : (string)$channeledAccount) : (string)$channeledAccount;
            $channeledCampaignId = is_object($channeledCampaign) ? (method_exists($channeledCampaign, 'getPlatformId') ? $channeledCampaign->getPlatformId() : (string)$channeledCampaign) : (string)$channeledCampaign;
            $periodValue = is_object($period) && isset($period->value) ? $period->value : (string)$period;

            $rows = self::tagReportPass(self::preprocessRows($rows), 'pmax_placement');

            return UniversalMetricConverter::convert($rows, [
                'channel'              => 'google_ads',
                'period'               => $periodValue,
                'platform_id_field'    => 'campaign.id',
                'date_field'           => 'segments.date',
                'metrics'              => ['impressions' => 'impressions'],
                'dimensions'           => ['report_pass', 'placement', 'placement_type', 'placement_display_name'],
                'metadata_fields'      => ['placement_target_url'],
                'context'              => UniversalMetricConverter::getUniversalContext([
                    'account'            => $account,
                    'channeledAccount'   => $channeledAccount,
                    'channeledAccountId' => $channeledAccountId,
                    'campaign'           => $campaign,
                    'channeledCampaign'  => $channeledCampaign,
                    'level'              => 'campaign',
                    'currency'           => $currency,
                    'sourceCurrency'     => $currency,
                ]),
                'row_key_fields'       => [
                    'campaign.id' => ['campaign', 'channeledCampaign'],
                ],
                'row_entity_fields'    => [
                    'campaign.id' => 'channeledCampaign',
                ],
                'fallback_platform_id' => $channeledCampaignId
            ], $logger);
        }

        /**
         * Converts Google Ads hourly campaign rows (segments.hour) into metrics.
         * Tagged with report_pass='hourly' to isolate from base daily totals.
         */
        public static function hourlyMetrics(
            array              $rows,
            ?LoggerInterface   $logger = null,
            object|string|null $channeledAccount = null,
            object|string|null $campaign = null,
            object|string|null $channeledCampaign = null,
            object|string|null $period = 'daily',
            array              $metricsToProcess = [],
            ?string            $customFields = null,
            object|string|null $account = null,
            ?string            $currency = null,
        ): ArrayCollection
        {
            $defaultMetrics = ['spend', 'impressions', 'clicks', 'conversions', 'conversion_value'];
            $metricsList = !empty($metricsToProcess) ? $metricsToProcess : ($customFields ? explode(',', $customFields) : $defaultMetrics);

            $channeledAccountId = is_object($channeledAccount) ? (method_exists($channeledAccount, 'getId') ? $channeledAccount->getId() : (string)$channeledAccount) : (string)$channeledAccount;
            $channeledCampaignId = is_object($channeledCampaign) ? (method_exists($channeledCampaign, 'getPlatformId') ? $channeledCampaign->getPlatformId() : (string)$channeledCampaign) : (string)$channeledCampaign;
            $periodValue = is_object($period) && isset($period->value) ? $period->value : (string)$period;

            $rows = self::tagReportPass(self::preprocessRows($rows), 'hourly');

            return UniversalMetricConverter::convert($rows, [
                'channel'              => 'google_ads',
                'period'               => $periodValue,
                'platform_id_field'    => 'campaign.id',
                'date_field'           => 'segments.date',
                'metrics'              => array_combine($metricsList, $metricsList),
                'dimensions'           => ['report_pass', 'hour', 'campaign.advertising_channel_type'],
                'metadata_fields'      => self::METADATA_FIELDS,
                'context'              => UniversalMetricConverter::getUniversalContext([
                    'account'            => $account,
                    'channeledAccount'   => $channeledAccount,
                    'channeledAccountId' => $channeledAccountId,
                    'campaign'           => $campaign,
                    'channeledCampaign'  => $channeledCampaign,
                    'level'              => 'campaign',
                    'currency'           => $currency,
                    'sourceCurrency'     => $currency,
                ]),
                'row_key_fields'       => [
                    'campaign.id' => ['campaign', 'channeledCampaign'],
                ],
                'row_entity_fields'    => [
                    'campaign.id' => 'channeledCampaign',
                ],
                'fallback_platform_id' => $channeledCampaignId
            ], $logger);
        }

        /**
         * Converts Google Ads conversion action rows (segments.conversion_action_name/category).
         * Tagged with report_pass='conversion_action' to isolate from base campaign totals.
         */
        public static function conversionActionMetrics(
            array              $rows,
            ?LoggerInterface   $logger = null,
            object|string|null $channeledAccount = null,
            object|string|null $campaign = null,
            object|string|null $channeledCampaign = null,
            object|string|null $period = 'daily',
            array              $metricsToProcess = [],
            ?string            $customFields = null,
            object|string|null $account = null,
            ?string            $currency = null,
        ): ArrayCollection
        {
            $defaultMetrics = ['conversions', 'conversion_value'];
            $metricsList = !empty($metricsToProcess) ? $metricsToProcess : ($customFields ? explode(',', $customFields) : $defaultMetrics);

            $channeledAccountId = is_object($channeledAccount) ? (method_exists($channeledAccount, 'getId') ? $channeledAccount->getId() : (string)$channeledAccount) : (string)$channeledAccount;
            $channeledCampaignId = is_object($channeledCampaign) ? (method_exists($channeledCampaign, 'getPlatformId') ? $channeledCampaign->getPlatformId() : (string)$channeledCampaign) : (string)$channeledCampaign;
            $periodValue = is_object($period) && isset($period->value) ? $period->value : (string)$period;

            $rows = self::tagReportPass(self::preprocessRows($rows), 'conversion_action');

            return UniversalMetricConverter::convert($rows, [
                'channel'              => 'google_ads',
                'period'               => $periodValue,
                'platform_id_field'    => 'campaign.id',
                'date_field'           => 'segments.date',
                'metrics'              => array_combine($metricsList, $metricsList),
                'dimensions'           => ['report_pass', 'conversion_action_name', 'conversion_action_category', 'campaign.advertising_channel_type'],
                'metadata_fields'      => self::METADATA_FIELDS,
                'context'              => UniversalMetricConverter::getUniversalContext([
                    'account'            => $account,
                    'channeledAccount'   => $channeledAccount,
                    'channeledAccountId' => $channeledAccountId,
                    'campaign'           => $campaign,
                    'channeledCampaign'  => $channeledCampaign,
                    'level'              => 'campaign',
                    'currency'           => $currency,
                    'sourceCurrency'     => $currency,
                ]),
                'row_key_fields'       => [
                    'campaign.id' => ['campaign', 'channeledCampaign'],
                ],
                'row_entity_fields'    => [
                    'campaign.id' => 'channeledCampaign',
                ],
                'fallback_platform_id' => $channeledCampaignId
            ], $logger);
        }

        /**
         * Converts Google Ads geographic_view rows into metrics.
         * Tagged with report_pass='geographic' and preserves geo_location_type
         * (LOCATION_OF_PRESENCE / AREA_OF_INTEREST) plus explicit source IDs when unresolved.
         *
         * @param array<string, array<string, string>> $geoTargetMap
         */
        public static function geographicMetrics(
            array              $rows,
            ?LoggerInterface   $logger = null,
            object|string|null $channeledAccount = null,
            object|string|null $campaign = null,
            object|string|null $channeledCampaign = null,
            object|string|null $period = 'daily',
            array              $metricsToProcess = [],
            ?string            $customFields = null,
            object|string|null $account = null,
            ?string            $currency = null,
            array              $geoTargetMap = [],
        ): ArrayCollection
        {
            $defaultMetrics = ['spend', 'impressions', 'clicks', 'conversions', 'conversion_value'];
            $metricsList = !empty($metricsToProcess) ? $metricsToProcess : ($customFields ? explode(',', $customFields) : $defaultMetrics);

            $channeledAccountId = is_object($channeledAccount) ? (method_exists($channeledAccount, 'getId') ? $channeledAccount->getId() : (string)$channeledAccount) : (string)$channeledAccount;
            $channeledCampaignId = is_object($channeledCampaign) ? (method_exists($channeledCampaign, 'getPlatformId') ? $channeledCampaign->getPlatformId() : (string)$channeledCampaign) : (string)$channeledCampaign;
            $periodValue = is_object($period) && isset($period->value) ? $period->value : (string)$period;

            $processed = self::tagReportPass(self::preprocessRows($rows), 'geographic');
            $enriched = array_map(static function (array $row) use ($geoTargetMap): array {
                $countryCrit = (string)($row['geo_country_criterion_id'] ?? '');
                if ($countryCrit !== '') {
                    $resolved = $geoTargetMap[$countryCrit]
                        ?? $geoTargetMap["geoTargetConstants/{$countryCrit}"]
                        ?? null;
                    if (is_array($resolved) && !empty($resolved['country_code'])) {
                        $row['country_code'] = strtoupper((string)$resolved['country_code']);
                    } else {
                        $row['geo_unresolved_country'] = "geoTargetConstants/{$countryCrit}";
                    }
                }

                $regionRef = (string)($row['geo_region_resource'] ?? '');
                if ($regionRef !== '') {
                    $resolvedRegion = $geoTargetMap[$regionRef] ?? null;
                    if (is_array($resolvedRegion) && !empty($resolvedRegion['name'])) {
                        $row['state'] = (string)$resolvedRegion['name'];
                    } else {
                        $row['geo_unresolved_region'] = $regionRef;
                    }
                }

                $cityRef = (string)($row['geo_city_resource'] ?? '');
                if ($cityRef !== '') {
                    $resolvedCity = $geoTargetMap[$cityRef] ?? null;
                    if (is_array($resolvedCity) && !empty($resolvedCity['name'])) {
                        $row['city'] = (string)$resolvedCity['name'];
                    } else {
                        $row['geo_unresolved_city'] = $cityRef;
                    }
                }

                return $row;
            }, $processed);

            return UniversalMetricConverter::convert($enriched, [
                'channel'              => 'google_ads',
                'period'               => $periodValue,
                'platform_id_field'    => 'campaign.id',
                'date_field'           => 'segments.date',
                'metrics'              => array_combine($metricsList, $metricsList),
                'dimensions'           => [
                    'report_pass',
                    'geo_location_type',
                    'geo_country_criterion_id',
                    'geo_unresolved_country',
                    'geo_unresolved_region',
                    'geo_unresolved_city',
                ],
                'metadata_fields'      => self::METADATA_FIELDS,
                'context'              => UniversalMetricConverter::getUniversalContext([
                    'account'            => $account,
                    'channeledAccount'   => $channeledAccount,
                    'channeledAccountId' => $channeledAccountId,
                    'campaign'           => $campaign,
                    'channeledCampaign'  => $channeledCampaign,
                    'level'              => 'campaign',
                    'currency'           => $currency,
                    'sourceCurrency'     => $currency,
                ]),
                'row_key_fields'       => [
                    'campaign.id' => ['campaign', 'channeledCampaign'],
                    'state'       => ['state'],
                    'city'        => ['city'],
                ],
                'row_entity_fields'    => [
                    'campaign.id' => 'channeledCampaign',
                ],
                'fallback_platform_id' => $channeledCampaignId
            ], $logger);
        }

        /**
         * Converts Google Ads campaign_search_term_insight rows into metrics.
         * Tagged with report_pass='pmax_search_insight'. Excludes spend (ADS-07).
         */
        public static function pmaxSearchInsightMetrics(
            array              $rows,
            ?LoggerInterface   $logger = null,
            object|string|null $channeledAccount = null,
            object|string|null $campaign = null,
            object|string|null $channeledCampaign = null,
            object|string|null $period = 'daily',
            array              $metricsToProcess = [],
            ?string            $customFields = null,
            object|string|null $account = null,
            ?string            $currency = null,
        ): ArrayCollection
        {
            $defaultMetrics = ['clicks', 'impressions', 'conversions', 'conversion_value'];
            $metricsList = !empty($metricsToProcess) ? $metricsToProcess : ($customFields ? explode(',', $customFields) : $defaultMetrics);

            $channeledAccountId = is_object($channeledAccount) ? (method_exists($channeledAccount, 'getId') ? $channeledAccount->getId() : (string)$channeledAccount) : (string)$channeledAccount;
            $channeledCampaignId = is_object($channeledCampaign) ? (method_exists($channeledCampaign, 'getPlatformId') ? $channeledCampaign->getPlatformId() : (string)$channeledCampaign) : (string)$channeledCampaign;
            $periodValue = is_object($period) && isset($period->value) ? $period->value : (string)$period;

            $rows = self::tagReportPass(self::preprocessRows($rows), 'pmax_search_insight');

            return UniversalMetricConverter::convert($rows, [
                'channel'              => 'google_ads',
                'period'               => $periodValue,
                'platform_id_field'    => 'campaign.id',
                'date_field'           => 'segments.date',
                'metrics'              => array_combine($metricsList, $metricsList),
                'dimensions'           => ['report_pass', 'search_category'],
                'metadata_fields'      => self::METADATA_FIELDS,
                'context'              => UniversalMetricConverter::getUniversalContext([
                    'account'            => $account,
                    'channeledAccount'   => $channeledAccount,
                    'channeledAccountId' => $channeledAccountId,
                    'campaign'           => $campaign,
                    'channeledCampaign'  => $channeledCampaign,
                    'level'              => 'campaign',
                    'currency'           => $currency,
                    'sourceCurrency'     => $currency,
                ]),
                'row_key_fields'       => [
                    'campaign.id' => ['campaign', 'channeledCampaign'],
                    'pmax_query'  => ['query'],
                ],
                'row_entity_fields'    => [
                    'campaign.id' => 'channeledCampaign',
                    'pmax_query'  => 'query',
                ],
                'fallback_platform_id' => $channeledCampaignId
            ], $logger);
        }

        /**
         * Converts Google Ads asset_group_asset rows into metrics/labels.
         * Tagged with report_pass='pmax_asset' and namespaced asset_group:{id}.
         */
        public static function pmaxAssetMetrics(
            array              $rows,
            ?LoggerInterface   $logger = null,
            object|string|null $channeledAccount = null,
            object|string|null $campaign = null,
            object|string|null $channeledCampaign = null,
            object|string|null $period = 'daily',
            array              $metricsToProcess = [],
            ?string            $customFields = null,
            object|string|null $account = null,
            ?string            $currency = null,
        ): ArrayCollection
        {
            $defaultMetrics = ['impressions', 'clicks', 'conversions', 'conversion_value'];
            $metricsList = !empty($metricsToProcess) ? $metricsToProcess : ($customFields ? explode(',', $customFields) : $defaultMetrics);

            $channeledAccountId = is_object($channeledAccount) ? (method_exists($channeledAccount, 'getId') ? $channeledAccount->getId() : (string)$channeledAccount) : (string)$channeledAccount;
            $channeledCampaignId = is_object($channeledCampaign) ? (method_exists($channeledCampaign, 'getPlatformId') ? $channeledCampaign->getPlatformId() : (string)$channeledCampaign) : (string)$channeledCampaign;
            $periodValue = is_object($period) && isset($period->value) ? $period->value : (string)$period;

            $rows = self::tagReportPass(self::preprocessRows($rows), 'pmax_asset');

            return UniversalMetricConverter::convert($rows, [
                'channel'              => 'google_ads',
                'period'               => $periodValue,
                'platform_id_field'    => 'asset.id',
                'date_field'           => 'segments.date',
                'metrics'              => array_combine($metricsList, $metricsList),
                'dimensions'           => ['report_pass', 'asset_field_type'],
                'metadata_fields'      => ['asset.name', 'asset.type'],
                'context'              => UniversalMetricConverter::getUniversalContext([
                    'account'            => $account,
                    'channeledAccount'   => $channeledAccount,
                    'channeledAccountId' => $channeledAccountId,
                    'campaign'           => $campaign,
                    'channeledCampaign'  => $channeledCampaign,
                    'level'              => 'ad_group',
                    'currency'           => $currency,
                    'sourceCurrency'     => $currency,
                ]),
                'row_key_fields'       => [
                    'campaign.id'             => ['campaign', 'channeledCampaign'],
                    'asset_group_namespaced'  => ['channeledAdGroup'],
                    'asset.id'                => ['creative'],
                ],
                'row_entity_fields'    => [
                    'campaign.id'             => 'channeledCampaign',
                    'asset_group_namespaced'  => 'channeledAdGroup',
                    'asset.id'                => 'creative',
                ],
                'fallback_platform_id' => $channeledCampaignId
            ], $logger);
        }

        /**
         * Metrics proxy for dynamic levels.
         */
        public static function metrics(
            array              $rows,
            object|string      $channeledAccount,
            string             $level = 'account',
            ?LoggerInterface   $logger = null,
            object|string|null $account = null,
            ?string            $currency = null,
            array              $geoTargetMap = [],
        ): ArrayCollection
        {
            return match ($level) {
                'campaign' => self::campaignMetrics(rows: $rows, logger: $logger, channeledAccount: $channeledAccount, account: $account),
                'ad_group', 'adset' => self::adGroupMetrics(rows: $rows, logger: $logger, channeledAccount: $channeledAccount, account: $account),
                'ad' => self::adMetrics(rows: $rows, logger: $logger, channeledAccount: $channeledAccount, account: $account),
                'search_term', 'query' => self::searchTermMetrics(rows: $rows, logger: $logger, channeledAccount: $channeledAccount, account: $account),
                'pmax_network' => self::pmaxNetworkMetrics(rows: $rows, logger: $logger, channeledAccount: $channeledAccount, account: $account, currency: $currency),
                'pmax_placement' => self::pmaxPlacementMetrics(rows: $rows, logger: $logger, channeledAccount: $channeledAccount, account: $account, currency: $currency),
                'hourly' => self::hourlyMetrics(rows: $rows, logger: $logger, channeledAccount: $channeledAccount, account: $account, currency: $currency),
                'conversion_action' => self::conversionActionMetrics(rows: $rows, logger: $logger, channeledAccount: $channeledAccount, account: $account, currency: $currency),
                'geographic' => self::geographicMetrics(rows: $rows, logger: $logger, channeledAccount: $channeledAccount, account: $account, currency: $currency, geoTargetMap: $geoTargetMap),
                'pmax_search_insight' => self::pmaxSearchInsightMetrics(rows: $rows, logger: $logger, channeledAccount: $channeledAccount, account: $account, currency: $currency),
                'pmax_asset' => self::pmaxAssetMetrics(rows: $rows, logger: $logger, channeledAccount: $channeledAccount, account: $account, currency: $currency),
                default => self::customerMetrics(rows: $rows, logger: $logger, channeledAccount: $channeledAccount, account: $account, currency: $currency),
            };
        }

        private static function tagReportPass(array $rows, string $reportPass): array
        {
            return array_map(static function (array $row) use ($reportPass): array {
                $row['report_pass'] = $reportPass;
                return $row;
            }, $rows);
        }

        /**
         * Pre-processes Google Ads rows, mapping GAQL fields to simple metric names.
         * For example, flattens `metrics.cost_micros` into `spend`, dividing by 1M to maintain precision.
         */
        private static function preprocessRows(array $rows): array
        {
            return array_map(function ($row) {
                $processed = [];

                // Flatten GAQL results. Google Ads returns nested arrays e.g. ['metrics' => ['cost_micros' => '1000000'], 'segments' => ['date' => '2025-01-01']]
                $flatten = function ($array, $prefix = '') use (&$flatten, &$processed) {
                    foreach ($array as $key => $value) {
                        $newKey = $prefix ? $prefix . '.' . $key : $key;
                        if (is_array($value) && !empty($value)) {
                            // Only flatten if it is an associative array (has string keys)
                            if (count(array_filter(array_keys($value), 'is_string')) > 0) {
                                $flatten($value, $newKey);
                            } else {
                                $processed[$newKey] = $value;
                            }
                        } else {
                            $processed[$newKey] = $value;
                        }
                    }
                };

                $flatten($row);

                // Derived metrics mappings - convert micros to currency units and provide canonical aliases
                // Note: Google Ads REST API returns camelCase properties (costMicros, costPerConversion, averageCpc, conversionsValue)
                $costMicros = $processed['metrics.costMicros'] ?? $processed['metrics.cost_micros'] ?? null;
                if ($costMicros !== null) {
                    $spendVal = (float)$costMicros / 1000000;
                    $processed['metrics.cost_micros'] = $spendVal;
                    $processed['metrics.costMicros'] = $spendVal;
                    $processed['spend'] = $spendVal;
                }

                $costPerConversion = $processed['metrics.costPerConversion'] ?? $processed['metrics.cost_per_conversion'] ?? null;
                if ($costPerConversion !== null) {
                    $cpcVal = (float)$costPerConversion / 1000000;
                    $processed['metrics.cost_per_conversion'] = $cpcVal;
                    $processed['cost_per_conversion'] = $cpcVal;
                }

                $averageCpc = $processed['metrics.averageCpc'] ?? $processed['metrics.average_cpc'] ?? null;
                if ($averageCpc !== null) {
                    $avgCpcVal = (float)$averageCpc / 1000000;
                    $processed['metrics.average_cpc'] = $avgCpcVal;
                    $processed['cpc'] = $avgCpcVal;
                }

                $conversionsValue = $processed['metrics.conversionsValue'] ?? $processed['metrics.conversions_value'] ?? null;
                if ($conversionsValue !== null) {
                    $convVal = (float)$conversionsValue;
                    $processed['conversions_value'] = $convVal;
                    $processed['conversion_value'] = $convVal;
                    $processed['revenue'] = $convVal;
                }

                if (isset($processed['metrics.conversions'])) {
                    $processed['conversions'] = (float)$processed['metrics.conversions'];
                }
                if (isset($processed['metrics.clicks'])) {
                    $processed['clicks'] = (int)$processed['metrics.clicks'];
                }
                if (isset($processed['metrics.impressions'])) {
                    $processed['impressions'] = (int)$processed['metrics.impressions'];
                }

                // Normalize segments.device to canonical lowercase format
                if (isset($processed['segments.device'])) {
                    $deviceNorm = match (strtoupper((string)$processed['segments.device'])) {
                        'DESKTOP' => 'desktop',
                        'HIGH_END_MOBILE', 'MOBILE' => 'mobile',
                        'TABLET' => 'tablet',
                        'CONNECTED_TV' => 'connected_tv',
                        default => strtolower((string)$processed['segments.device']),
                    };
                    $processed['segments.device'] = $deviceNorm;
                    $processed['device'] = $deviceNorm;
                    $processed['device_type'] = $deviceNorm;
                }

                // Normalize campaign.advertising_channel_type (REST API returns camelCase advertisingChannelType)
                $channelType = $processed['campaign.advertising_channel_type'] ?? $processed['campaign.advertisingChannelType'] ?? null;
                if ($channelType !== null && trim((string)$channelType) !== '') {
                    $processed['campaign.advertising_channel_type'] = strtoupper(trim((string)$channelType));
                }

                // Normalize segments.ad_network_type preserving exact v26 enum returned by the resource
                $adNetworkType = $processed['segments.ad_network_type'] ?? $processed['segments.adNetworkType'] ?? null;
                if ($adNetworkType !== null && trim((string)$adNetworkType) !== '') {
                    $networkNorm = strtoupper(trim((string)$adNetworkType));
                    $processed['segments.ad_network_type'] = $networkNorm;
                    $processed['ad_network_type'] = $networkNorm;
                }

                // Normalize segments.hour as integer 0..23 (API INT32; formatting to 2 digits is presentation-only)
                if (array_key_exists('segments.hour', $processed) && $processed['segments.hour'] !== null && $processed['segments.hour'] !== '') {
                    $hourInt = (int)$processed['segments.hour'];
                    if ($hourInt >= 0 && $hourInt <= 23) {
                        $processed['segments.hour'] = $hourInt;
                        $processed['hour'] = (string)$hourInt;
                    }
                }

                // Normalize performance_max_placement_view fields (REST camelCase and snake_case)
                $placement = $processed['performance_max_placement_view.placement']
                    ?? $processed['performanceMaxPlacementView.placement']
                    ?? null;
                if ($placement !== null && trim((string)$placement) !== '') {
                    $processed['placement'] = trim((string)$placement);
                }

                $placementType = $processed['performance_max_placement_view.placement_type']
                    ?? $processed['performanceMaxPlacementView.placementType']
                    ?? null;
                if ($placementType !== null && trim((string)$placementType) !== '') {
                    $processed['placement_type'] = strtoupper(trim((string)$placementType));
                }

                $placementDisplayName = $processed['performance_max_placement_view.display_name']
                    ?? $processed['performanceMaxPlacementView.displayName']
                    ?? null;
                if ($placementDisplayName !== null && trim((string)$placementDisplayName) !== '') {
                    $processed['placement_display_name'] = trim((string)$placementDisplayName);
                }

                $placementTargetUrl = $processed['performance_max_placement_view.target_url']
                    ?? $processed['performanceMaxPlacementView.targetUrl']
                    ?? null;
                if ($placementTargetUrl !== null && trim((string)$placementTargetUrl) !== '') {
                    $processed['placement_target_url'] = trim((string)$placementTargetUrl);
                }

                // Normalize conversion action segments
                $convActionName = $processed['segments.conversion_action_name']
                    ?? $processed['segments.conversionActionName']
                    ?? null;
                if ($convActionName !== null && trim((string)$convActionName) !== '') {
                    $processed['conversion_action_name'] = trim((string)$convActionName);
                }

                $convActionCategory = $processed['segments.conversion_action_category']
                    ?? $processed['segments.conversionActionCategory']
                    ?? null;
                if ($convActionCategory !== null && trim((string)$convActionCategory) !== '') {
                    $processed['conversion_action_category'] = strtoupper(trim((string)$convActionCategory));
                }

                // Normalize geographic_view attributes & optional geo segments
                $geoLocationType = $processed['geographic_view.location_type']
                    ?? $processed['geographicView.locationType']
                    ?? null;
                if ($geoLocationType !== null && trim((string)$geoLocationType) !== '') {
                    $processed['geo_location_type'] = strtoupper(trim((string)$geoLocationType));
                }

                $geoCountryCrit = $processed['geographic_view.country_criterion_id']
                    ?? $processed['geographicView.countryCriterionId']
                    ?? null;
                if ($geoCountryCrit !== null && trim((string)$geoCountryCrit) !== '') {
                    $processed['geo_country_criterion_id'] = trim((string)$geoCountryCrit);
                }

                $geoRegion = $processed['segments.geo_target_region']
                    ?? $processed['segments.geoTargetRegion']
                    ?? null;
                if ($geoRegion !== null && trim((string)$geoRegion) !== '') {
                    $processed['geo_region_resource'] = trim((string)$geoRegion);
                }

                $geoCity = $processed['segments.geo_target_city']
                    ?? $processed['segments.geoTargetCity']
                    ?? null;
                if ($geoCity !== null && trim((string)$geoCity) !== '') {
                    $processed['geo_city_resource'] = trim((string)$geoCity);
                }

                // Normalize campaign_search_term_insight.category_label
                $searchCategory = $processed['campaign_search_term_insight.category_label']
                    ?? $processed['campaignSearchTermInsight.categoryLabel']
                    ?? null;
                if ($searchCategory !== null && trim((string)$searchCategory) !== '') {
                    $cleanCategory = trim((string)$searchCategory);
                    $processed['search_category'] = $cleanCategory;
                    $classifiableTheme = self::extractClassifiablePmaxTheme($cleanCategory);
                    if ($classifiableTheme !== null) {
                        $processed['pmax_query'] = $classifiableTheme;
                    }
                }

                // Normalize asset_group & asset_group_asset fields
                $assetGroupId = $processed['asset_group.id'] ?? $processed['assetGroup.id'] ?? null;
                if ($assetGroupId !== null && trim((string)$assetGroupId) !== '') {
                    $processed['asset_group_namespaced'] = 'asset_group:' . trim((string)$assetGroupId);
                }
                $assetFieldType = $processed['asset_group_asset.field_type']
                    ?? $processed['assetGroupAsset.fieldType']
                    ?? null;
                if ($assetFieldType !== null && trim((string)$assetFieldType) !== '') {
                    $processed['asset_field_type'] = strtoupper(trim((string)$assetFieldType));
                }
                $assetPerfLabel = $processed['asset_group_asset.performance_label']
                    ?? $processed['assetGroupAsset.performanceLabel']
                    ?? null;
                if ($assetPerfLabel !== null && trim((string)$assetPerfLabel) !== '') {
                    $processed['asset_performance_label'] = strtoupper(trim((string)$assetPerfLabel));
                }

                // Normalize call metrics (additive counts)
                $phoneCalls = $processed['metrics.phone_calls'] ?? $processed['metrics.phoneCalls'] ?? null;
                if ($phoneCalls !== null && $phoneCalls !== '') {
                    $processed['phone_calls'] = (int)$phoneCalls;
                }
                $phoneImpressions = $processed['metrics.phone_impressions'] ?? $processed['metrics.phoneImpressions'] ?? null;
                if ($phoneImpressions !== null && $phoneImpressions !== '') {
                    $processed['phone_impressions'] = (int)$phoneImpressions;
                }

                // Normalize auction impression share ratios (0..1, non-additive ADS-08)
                $shareFields = [
                    'search_impression_share' => ['metrics.search_impression_share', 'metrics.searchImpressionShare'],
                    'search_budget_lost_impression_share' => ['metrics.search_budget_lost_impression_share', 'metrics.searchBudgetLostImpressionShare'],
                    'search_rank_lost_impression_share' => ['metrics.search_rank_lost_impression_share', 'metrics.searchRankLostImpressionShare'],
                ];
                foreach ($shareFields as $targetKey => [$snakeKey, $camelKey]) {
                    $rawShare = $processed[$snakeKey] ?? $processed[$camelKey] ?? null;
                    if ($rawShare !== null && is_numeric($rawShare)) {
                        $val = (float)$rawShare;
                        if ($val >= 0.0 && $val <= 1.0) {
                            $processed[$targetKey] = $val;
                        }
                    }
                }

                // Keep the original nested objects for backwards compatibility or fallback
                $processed = array_merge($row, $processed);

                return $processed;
            }, $rows);
        }

        /**
         * Returns a classifiable PMax search theme label, or null for blank / synthetic catch-all buckets
         * so TypeSafe classification is never wasted on unclassifiable labels.
         */
        public static function extractClassifiablePmaxTheme(?string $label): ?string
        {
            if ($label === null) {
                return null;
            }

            $trimmed = trim($label);
            if ($trimmed === '') {
                return null;
            }

            $lower = mb_strtolower($trimmed);
            $ignored = [
                'other',
                'other search categories',
                '(not set)',
                'not set',
                'unknown',
                'unspecified',
                'uncategorized',
            ];

            if (in_array($lower, $ignored, true)) {
                return null;
            }

            return $trimmed;
        }
    }
