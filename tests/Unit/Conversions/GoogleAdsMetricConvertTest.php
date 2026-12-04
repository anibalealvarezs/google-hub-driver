<?php

namespace Tests\Unit\Conversions;

use Anibalealvarezs\GoogleHubDriver\Conversions\GoogleAdsMetricConvert;
use Anibalealvarezs\ApiDriverCore\Classes\UniversalEntity;
use PHPUnit\Framework\TestCase;

class GoogleAdsMetricConvertTest extends TestCase
{
    public function testCustomerMetricsConversion(): void
    {
        $rows = [
            [
                'customer' => ['id' => '12345'],
                'metrics' => [
                    'cost_micros' => '1500000', // 1.5
                    'impressions' => '1000',
                    'clicks' => '50',
                    'conversions' => '2',
                ],
                'segments' => [
                    'date' => '2025-01-01',
                    'device' => 'MOBILE'
                ]
            ]
        ];

        $collection = GoogleAdsMetricConvert::customerMetrics(
            rows: $rows,
            logger: null,
            channeledAccount: 'acc1',
            period: 'daily',
            account: 'acc1'
        );
        
        $this->assertCount(4, $collection);

        $spendMetric = $collection->filter(fn(UniversalEntity $e) => $e->name === 'spend')->first();
        $this->assertNotNull($spendMetric);
        $this->assertEquals(1.5, $spendMetric->value);
        $this->assertEquals('2025-01-01', $spendMetric->metricDate);
        $this->assertEquals('12345', $spendMetric->platformId);
        $this->assertEquals('google_ads', $spendMetric->channel);
        
        $impressionsMetric = $collection->filter(fn(UniversalEntity $e) => $e->name === 'impressions')->first();
        $this->assertEquals(1000, $impressionsMetric->value);

        $clicksMetric = $collection->filter(fn(UniversalEntity $e) => $e->name === 'clicks')->first();
        $this->assertEquals(50, $clicksMetric->value);

        $conversionsMetric = $collection->filter(fn(UniversalEntity $e) => $e->name === 'conversions')->first();
        $this->assertEquals(2, $conversionsMetric->value);
    }

    public function testConversionValueIsStoredSeparatelyFromSpend(): void
    {
        foreach (['conversionsValue' => '10', 'conversions_value' => '0'] as $field => $value) {
            $metrics = GoogleAdsMetricConvert::customerMetrics(
                rows: [[
                    'customer' => ['id' => '12345'],
                    'metrics' => ['cost_micros' => '2000000', $field => $value],
                    'segments' => ['date' => '2026-10-01', 'device' => 'MOBILE'],
                ]],
                channeledAccount: 'acc1',
            );
            $byName = [];
            foreach ($metrics as $metric) {
                $byName[$metric->name] = $metric->value;
            }

            $this->assertEquals(['spend' => 2.0, 'conversion_value' => (float) $value], $byName);
            $this->assertArrayNotHasKey('roas_purchase', $byName);
        }
    }

    public function testCampaignMetricsConversion(): void
    {
        $rows = [
            [
                'campaign' => ['id' => '98765'],
                'metrics' => [
                    'cost_micros' => '5000000', // 5.0
                ],
                'segments' => [
                    'date' => '2025-01-02',
                    'device' => 'DESKTOP'
                ]
            ]
        ];

        $collection = GoogleAdsMetricConvert::campaignMetrics($rows, null, 'acc1', 'cmp1', 'cmp1', 'daily', ['spend']);
        
        $this->assertCount(1, $collection);

        $spendMetric = $collection->first();
        $this->assertEquals('spend', $spendMetric->name);
        $this->assertEquals(5.0, $spendMetric->value);
        $this->assertEquals('2025-01-02', $spendMetric->metricDate);
        $this->assertEquals('98765', $spendMetric->platformId);
        $this->assertEquals('98765', $spendMetric->channeledCampaignPlatformId);
    }

    public function testPmaxNetworkMetricsConversionTagsReportPassAndPreservesV26Enum(): void
    {
        $rows = [
            [
                'campaign' => ['id' => '555', 'advertisingChannelType' => 'PERFORMANCE_MAX'],
                'metrics' => [
                    'costMicros' => '3500000',
                    'impressions' => '1200',
                    'clicks' => '40',
                    'conversions' => '3',
                    'conversionsValue' => '150.5',
                ],
                'segments' => [
                    'date' => '2026-11-10',
                    'device' => 'MOBILE',
                    'adNetworkType' => 'YOUTUBE',
                ],
            ],
        ];

        $collection = GoogleAdsMetricConvert::pmaxNetworkMetrics(
            rows: $rows,
            channeledAccount: 'acc1',
            account: 'acc1',
        );

        $this->assertCount(5, $collection);
        $spend = $collection->filter(fn(UniversalEntity $e) => $e->name === 'spend')->first();
        $this->assertNotNull($spend);
        $this->assertEquals(3.5, $spend->value);

        $dims = [];
        foreach ($spend->dimensions as $d) {
            $dims[$d['dimensionKey']] = $d['dimensionValue'];
        }
        $this->assertSame('pmax_network', $dims['report_pass'] ?? null);
        $this->assertSame('YOUTUBE', $dims['ad_network_type'] ?? null);
        $this->assertSame('PERFORMANCE_MAX', $dims['campaign.advertising_channel_type'] ?? null);
    }

    public function testPmaxPlacementMetricsConversionOnlyIngestsImpressionsAndTagsReportPass(): void
    {
        $rows = [
            [
                'campaign' => ['id' => '555', 'name' => 'PMax Main'],
                'performanceMaxPlacementView' => [
                    'displayName' => 'YouTube',
                    'placement' => 'youtube.com',
                    'placementType' => 'YOUTUBE_VIDEO',
                    'targetUrl' => 'https://youtube.com',
                ],
                'metrics' => [
                    'impressions' => '800',
                    'clicks' => '99', // must be ignored (ADS-06/ADS-09)
                    'costMicros' => '1000000', // must be ignored
                ],
                'segments' => [
                    'date' => '2026-11-10',
                ],
            ],
        ];

        $collection = GoogleAdsMetricConvert::pmaxPlacementMetrics(
            rows: $rows,
            channeledAccount: 'acc1',
            account: 'acc1',
        );

        $this->assertCount(1, $collection);
        $imp = $collection->first();
        $this->assertSame('impressions', $imp->name);
        $this->assertEquals(800, $imp->value);

        $dims = [];
        foreach ($imp->dimensions as $d) {
            $dims[$d['dimensionKey']] = $d['dimensionValue'];
        }
        $this->assertSame('pmax_placement', $dims['report_pass'] ?? null);
        $this->assertSame('youtube.com', $dims['placement'] ?? null);
        $this->assertSame('YOUTUBE_VIDEO', $dims['placement_type'] ?? null);
        $this->assertSame('YouTube', $dims['placement_display_name'] ?? null);
    }

    public function testHourlyMetricsConversionUsesIntegerHourAndTagsReportPass(): void
    {
        $rows = [
            [
                'campaign' => ['id' => '555', 'advertisingChannelType' => 'SEARCH'],
                'metrics' => ['cost_micros' => '1000000', 'clicks' => '10'],
                'segments' => ['date' => '2026-11-10', 'hour' => 9],
            ],
        ];

        $collection = GoogleAdsMetricConvert::hourlyMetrics(
            rows: $rows,
            channeledAccount: 'acc1',
            metricsToProcess: ['spend', 'clicks'],
            account: 'acc1',
        );

        $this->assertCount(2, $collection);
        $spend = $collection->filter(fn(UniversalEntity $e) => $e->name === 'spend')->first();
        $dims = [];
        foreach ($spend->dimensions as $d) {
            $dims[$d['dimensionKey']] = $d['dimensionValue'];
        }
        $this->assertSame('hourly', $dims['report_pass'] ?? null);
        $this->assertSame('9', $dims['hour'] ?? null);
    }

    public function testConversionActionMetricsConversionTagsReportPassAndIgnoresSpend(): void
    {
        $rows = [
            [
                'campaign' => ['id' => '555', 'advertisingChannelType' => 'PERFORMANCE_MAX'],
                'metrics' => [
                    'conversions' => '4',
                    'conversionsValue' => '320.5',
                    'costMicros' => '9000000', // must not be emitted by conversionActionMetrics default
                ],
                'segments' => [
                    'date' => '2026-11-10',
                    'conversionActionName' => 'Calls from ads',
                    'conversionActionCategory' => 'PHONE_CALL_LEAD',
                ],
            ],
        ];

        $collection = GoogleAdsMetricConvert::conversionActionMetrics(
            rows: $rows,
            channeledAccount: 'acc1',
            account: 'acc1',
        );

        $this->assertCount(2, $collection);
        $byName = [];
        foreach ($collection as $m) {
            $byName[$m->name] = $m;
        }
        $this->assertArrayHasKey('conversions', $byName);
        $this->assertArrayHasKey('conversion_value', $byName);
        $this->assertArrayNotHasKey('spend', $byName);

        $dims = [];
        foreach ($byName['conversions']->dimensions as $d) {
            $dims[$d['dimensionKey']] = $d['dimensionValue'];
        }
        $this->assertSame('conversion_action', $dims['report_pass'] ?? null);
        $this->assertSame('Calls from ads', $dims['conversion_action_name'] ?? null);
        $this->assertSame('PHONE_CALL_LEAD', $dims['conversion_action_category'] ?? null);
    }

    public function testGeographicMetricsConversionResolvesCountryAndPreservesUnresolvedIds(): void
    {
        $rows = [
            [
                'campaign' => ['id' => '555'],
                'geographicView' => ['countryCriterionId' => '2840', 'locationType' => 'LOCATION_OF_PRESENCE'],
                'metrics' => ['costMicros' => '2000000', 'clicks' => '10'],
                'segments' => [
                    'date' => '2026-11-10',
                    'geoTargetRegion' => 'geoTargetConstants/21137',
                    'geoTargetCity' => 'geoTargetConstants/1013962',
                ],
            ],
            [
                'campaign' => ['id' => '555'],
                'geographicView' => ['countryCriterionId' => '999999', 'locationType' => 'AREA_OF_INTEREST'],
                'metrics' => ['costMicros' => '1000000', 'clicks' => '5'],
                'segments' => [
                    'date' => '2026-11-10',
                    'geoTargetRegion' => 'geoTargetConstants/888888',
                ],
            ],
        ];

        $geoMap = [
            '2840' => ['country_code' => 'US', 'name' => 'United States'],
            'geoTargetConstants/21137' => ['country_code' => 'US', 'name' => 'California'],
            'geoTargetConstants/1013962' => ['country_code' => 'US', 'name' => 'Los Angeles'],
        ];

        $collection = GoogleAdsMetricConvert::geographicMetrics(
            rows: $rows,
            channeledAccount: 'acc1',
            metricsToProcess: ['spend'],
            account: 'acc1',
            geoTargetMap: $geoMap,
        );

        $this->assertCount(2, $collection);
        $items = array_values($collection->toArray());

        $this->assertSame('US', $items[0]->countryCode);
        $this->assertSame('California', $items[0]->state ?? null);
        $this->assertSame('Los Angeles', $items[0]->city ?? null);
        $dims0 = [];
        foreach ($items[0]->dimensions as $d) {
            $dims0[$d['dimensionKey']] = $d['dimensionValue'];
        }
        $this->assertSame('geographic', $dims0['report_pass'] ?? null);
        $this->assertSame('LOCATION_OF_PRESENCE', $dims0['geo_location_type'] ?? null);

        $this->assertNull($items[1]->countryCode);
        $dims1 = [];
        foreach ($items[1]->dimensions as $d) {
            $dims1[$d['dimensionKey']] = $d['dimensionValue'];
        }
        $this->assertSame('geographic', $dims1['report_pass'] ?? null);
        $this->assertSame('AREA_OF_INTEREST', $dims1['geo_location_type'] ?? null);
        $this->assertSame('geoTargetConstants/999999', $dims1['geo_unresolved_country'] ?? null);
        $this->assertSame('geoTargetConstants/888888', $dims1['geo_unresolved_region'] ?? null);
    }

    public function testPmaxSearchInsightAssetGroupNamespaceAndCallAuctionMetrics(): void
    {
        $insightRows = [[
            'campaign' => ['id' => '555'],
            'campaignSearchTermInsight' => ['id' => '11', 'categoryLabel' => 'running shoes'],
            'metrics' => ['clicks' => '20', 'impressions' => '400', 'conversions' => '2', 'conversionsValue' => '180', 'costMicros' => '5000000'],
            'segments' => ['date' => '2026-11-10'],
        ]];
        $insightCol = GoogleAdsMetricConvert::pmaxSearchInsightMetrics(rows: $insightRows, channeledAccount: 'acc1', account: 'acc1');
        $this->assertCount(4, $insightCol);
        $clicks = $insightCol->filter(fn(UniversalEntity $e) => $e->name === 'clicks')->first();
        $dims = [];
        foreach ($clicks->dimensions as $d) {
            $dims[$d['dimensionKey']] = $d['dimensionValue'];
        }
        $this->assertSame('pmax_search_insight', $dims['report_pass'] ?? null);
        $this->assertSame('running shoes', $dims['search_category'] ?? null);

        $agEntities = \Anibalealvarezs\GoogleHubDriver\Conversions\GoogleAdsEntityConvert::assetGroups([
            ['campaign' => ['id' => '555'], 'assetGroup' => ['id' => '901', 'name' => 'Shoes Group', 'status' => 'ENABLED']],
        ], 'acc1');
        $this->assertCount(1, $agEntities);
        $this->assertSame('asset_group:901', $agEntities->first()->platformId);
        $this->assertSame('ASSET_GROUP', $agEntities->first()->type);

        $agaEntities = \Anibalealvarezs\GoogleHubDriver\Conversions\GoogleAdsEntityConvert::assetGroupAssets([
            [
                'campaign' => ['id' => '555'],
                'assetGroup' => ['id' => '901', 'name' => 'Shoes Group'],
                'assetGroupAsset' => ['fieldType' => 'HEADLINE', 'performanceLabel' => 'BEST', 'status' => 'ENABLED'],
                'asset' => ['id' => '801', 'name' => 'Best Running Shoes', 'type' => 'TEXT'],
            ],
        ], 'acc1');
        $this->assertCount(1, $agaEntities);
        $this->assertSame('asset_group_asset:901:801:HEADLINE', $agaEntities->first()->platformId);
        $this->assertSame('asset_group:901', $agaEntities->first()->channeledAdGroupId);
        $this->assertSame('BEST', $agaEntities->first()->data['performance_label']);

        $assetMetricCol = GoogleAdsMetricConvert::pmaxAssetMetrics(
            rows: [[
                'campaign' => ['id' => '555'],
                'assetGroup' => ['id' => '901'],
                'assetGroupAsset' => ['fieldType' => 'HEADLINE', 'performanceLabel' => 'BEST'],
                'asset' => ['id' => '801', 'name' => 'Best Running Shoes', 'type' => 'TEXT'],
                'segments' => ['date' => '2026-11-10'],
                'metrics' => ['impressions' => '600', 'clicks' => '25', 'conversions' => '2', 'conversionsValue' => '120'],
            ]],
            channeledAccount: 'acc1',
            account: 'acc1',
        );
        $this->assertCount(4, $assetMetricCol);
        $impAsset = $assetMetricCol->filter(fn(UniversalEntity $e) => $e->name === 'impressions')->first();
        $this->assertNotNull($impAsset);
        $this->assertEquals(600, $impAsset->value);
        $assetDims = [];
        foreach ($impAsset->dimensions as $d) {
            $assetDims[$d['dimensionKey']] = $d['dimensionValue'];
        }
        $this->assertSame('pmax_asset', $assetDims['report_pass'] ?? null);
        $this->assertSame('HEADLINE', $assetDims['asset_field_type'] ?? null);
        $this->assertSame('BEST', $assetDims['asset_performance_label'] ?? null);

        $callShareRows = [[
            'campaign' => ['id' => '555', 'advertisingChannelType' => 'SEARCH'],
            'metrics' => [
                'phoneCalls' => '7',
                'phoneImpressions' => '50',
                'searchImpressionShare' => '0.68',
                'searchBudgetLostImpressionShare' => '0.12',
                'searchRankLostImpressionShare' => '0.20',
            ],
            'segments' => ['date' => '2026-11-10', 'device' => 'MOBILE'],
        ]];
        $callCol = GoogleAdsMetricConvert::campaignMetrics(
            rows: $callShareRows,
            channeledAccount: 'acc1',
            metricsToProcess: ['phone_calls', 'phone_impressions', 'search_impression_share', 'search_budget_lost_impression_share', 'search_rank_lost_impression_share'],
            account: 'acc1',
        );
        $byName = [];
        foreach ($callCol as $m) {
            $byName[$m->name] = $m->value;
        }
        $this->assertEquals([
            'phone_calls' => 7,
            'phone_impressions' => 50,
            'search_impression_share' => 0.68,
            'search_budget_lost_impression_share' => 0.12,
            'search_rank_lost_impression_share' => 0.20,
        ], $byName);
    }
}
