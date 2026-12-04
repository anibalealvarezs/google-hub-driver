<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers;

use Anibalealvarezs\GoogleApi\Services\GoogleAds\GoogleAdsApi;
use Anibalealvarezs\GoogleHubDriver\Drivers\GoogleAdsDriver;
use Anibalealvarezs\ApiDriverCore\Interfaces\AuthProviderInterface;
use DateTime;
use PHPUnit\Framework\TestCase;

class GoogleAdsDriverSyncTest extends TestCase
{
    public function testSyncProcessesChunksAndCallsDataProcessor(): void
    {
        $mockApi = $this->createMock(GoogleAdsApi::class);
        $mockApi->method('getConversionActionMetrics')
            ->willReturn([
                'results' => [[
                    'campaign' => ['id' => '700', 'advertisingChannelType' => 'PERFORMANCE_MAX'],
                    'metrics' => ['conversions' => '3', 'conversionsValue' => '150'],
                    'segments' => [
                        'date' => '2026-11-01',
                        'conversionActionName' => 'Lead Form',
                        'conversionActionCategory' => 'SUBMIT_LEAD_FORM',
                    ],
                ]],
            ]);

        $mockApi->method('getGeographicMetrics')
            ->willReturnCallback(function (
                string $customerId,
                string $startDate,
                string $endDate,
                array $metrics = [],
                array $segments = [],
                bool $includeRegion = false,
                bool $includeCity = false
            ): array {
                $this->assertTrue($includeRegion);
                $this->assertTrue($includeCity);
                return [
                    'results' => [[
                        'campaign' => ['id' => '700'],
                        'geographicView' => ['countryCriterionId' => '2840', 'locationType' => 'LOCATION_OF_PRESENCE'],
                        'metrics' => ['costMicros' => '1500000', 'clicks' => '8'],
                        'segments' => [
                            'date' => '2026-11-01',
                            'geoTargetRegion' => 'geoTargetConstants/21137',
                            'geoTargetCity' => 'geoTargetConstants/1013962',
                        ],
                    ]],
                ];
            });

        $mockApi->method('getMetricsForLevel')
            ->willReturn([
                'results' => [
                    [
                        'customer' => ['id' => '1234567890'],
                        'metrics' => [
                            'cost_micros' => '2500000', // 2.5 spend
                            'impressions' => '500',
                            'clicks' => '25',
                            'conversions' => '1',
                        ],
                        'segments' => [
                            'date' => '2026-01-01',
                            'device' => 'DESKTOP'
                        ]
                    ]
                ]
            ]);

        $mockAuth = $this->createMock(AuthProviderInterface::class);
        $mockAuth->method('hasCredentials')->willReturn(true);

        $logger = new \Psr\Log\NullLogger();
        $driver = new GoogleAdsDriver(null, $logger);
        $driver->setAuthProvider($mockAuth);
        $driver->setApi($mockApi);

        $processedCollection = null;
        $driver->setDataProcessor(function ($collection) use (&$processedCollection) {
            $processedCollection = $collection;
            return [
                'metrics' => $collection->count(),
                'rows' => 1,
                'duplicates' => 0
            ];
        });

        $config = [
            'ad_accounts' => [
                ['id' => '1234567890', 'enabled' => true]
            ],
            'cache_chunk_size' => '1 month',
            'AD_ACCOUNT' => [
                'ad_account_metrics' => true,
                'campaign_metrics' => false,
            ]
        ];

        $response = $driver->sync(
            startDate: new DateTime('2026-01-01'),
            endDate: new DateTime('2026-01-02'),
            config: $config
        );

        $this->assertEquals(200, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        $this->assertEquals('success', $body['status']);
        $this->assertEquals(4, $body['data']['metrics']); // spend, impressions, clicks, conversions
        $this->assertNotNull($processedCollection);
    }

    public function testSyncExecutesPhase1BreakdownPassesTaggedWithReportPass(): void
    {
        $mockApi = $this->createMock(GoogleAdsApi::class);
        $calls = [];

        $mockApi->method('getConversionActionMetrics')
            ->willReturn([
                'results' => [[
                    'campaign' => ['id' => '700', 'advertisingChannelType' => 'PERFORMANCE_MAX'],
                    'metrics' => ['conversions' => '3', 'conversionsValue' => '150'],
                    'segments' => [
                        'date' => '2026-11-01',
                        'conversionActionName' => 'Lead Form',
                        'conversionActionCategory' => 'SUBMIT_LEAD_FORM',
                    ],
                ]],
            ]);

        $mockApi->method('getGeographicMetrics')
            ->willReturnCallback(function (
                string $customerId,
                string $startDate,
                string $endDate,
                array $metrics = [],
                array $segments = [],
                bool $includeRegion = false,
                bool $includeCity = false
            ): array {
                $this->assertTrue($includeRegion);
                $this->assertTrue($includeCity);
                return [
                    'results' => [[
                        'campaign' => ['id' => '700'],
                        'geographicView' => ['countryCriterionId' => '2840', 'locationType' => 'LOCATION_OF_PRESENCE'],
                        'metrics' => ['costMicros' => '1500000', 'clicks' => '8'],
                        'segments' => [
                            'date' => '2026-11-01',
                            'geoTargetRegion' => 'geoTargetConstants/21137',
                            'geoTargetCity' => 'geoTargetConstants/1013962',
                        ],
                    ]],
                ];
            });

        $mockApi->method('getMetricsForLevel')
            ->willReturnCallback(function (
                string $customerId,
                string $level,
                string $startDate,
                string $endDate,
                array $metrics,
                array $segments = [],
                string $where = ''
            ) use (&$calls): array {
                $calls[] = compact('level', 'segments', 'where');

                if (in_array('segments.ad_network_type', $segments, true)) {
                    return [
                        'results' => [[
                            'campaign' => ['id' => '700', 'advertisingChannelType' => 'PERFORMANCE_MAX'],
                            'metrics' => ['costMicros' => '1000000', 'impressions' => '100', 'clicks' => '5', 'conversions' => '1'],
                            'segments' => ['date' => '2026-11-01', 'device' => 'DESKTOP', 'adNetworkType' => 'SEARCH'],
                        ]],
                    ];
                }

                if (in_array('segments.hour', $segments, true)) {
                    return [
                        'results' => [[
                            'campaign' => ['id' => '700', 'advertisingChannelType' => 'PERFORMANCE_MAX'],
                            'metrics' => ['costMicros' => '1000000', 'impressions' => '100', 'clicks' => '5', 'conversions' => '1'],
                            'segments' => ['date' => '2026-11-01', 'hour' => 14],
                        ]],
                    ];
                }

                if ($level === 'pmax_placement') {
                    return [
                        'results' => [[
                            'campaign' => ['id' => '700', 'name' => 'PMax'],
                            'performanceMaxPlacementView' => [
                                'displayName' => 'YouTube',
                                'placement' => 'youtube.com',
                                'placementType' => 'YOUTUBE_VIDEO',
                            ],
                            'metrics' => ['impressions' => '80'],
                            'segments' => ['date' => '2026-11-01'],
                        ]],
                    ];
                }

                return [
                    'results' => [[
                        'campaign' => ['id' => '700', 'advertisingChannelType' => 'PERFORMANCE_MAX'],
                        'metrics' => ['costMicros' => '1000000', 'impressions' => '100', 'clicks' => '5', 'conversions' => '1'],
                        'segments' => ['date' => '2026-11-01', 'device' => 'DESKTOP'],
                    ]],
                ];
            });

        if (method_exists(GoogleAdsApi::class, 'getPerformanceMaxPlacements')) {
            $mockApi->method('getPerformanceMaxPlacements')
                ->willReturn([
                    'results' => [[
                        'campaign' => ['id' => '700', 'name' => 'PMax'],
                        'performanceMaxPlacementView' => [
                            'displayName' => 'YouTube',
                            'placement' => 'youtube.com',
                            'placementType' => 'YOUTUBE_VIDEO',
                        ],
                        'metrics' => ['impressions' => '80'],
                        'segments' => ['date' => '2026-11-01'],
                    ]],
                ]);
        }

        $mockAuth = $this->createMock(AuthProviderInterface::class);
        $mockAuth->method('hasCredentials')->willReturn(true);

        $driver = new GoogleAdsDriver(null, new \Psr\Log\NullLogger());
        $driver->setAuthProvider($mockAuth);
        $driver->setApi($mockApi);

        $seenPasses = [];
        $driver->setDataProcessor(function ($collection) use (&$seenPasses) {
            foreach ($collection as $entity) {
                $pass = 'base';
                foreach ($entity->dimensions ?? [] as $d) {
                    if (($d['dimensionKey'] ?? null) === 'report_pass') {
                        $pass = $d['dimensionValue'];
                    }
                }
                $seenPasses[$pass] = ($seenPasses[$pass] ?? 0) + 1;
            }

            return ['metrics' => $collection->count(), 'rows' => 1, 'duplicates' => 0];
        });

        $response = $driver->sync(
            startDate: new DateTime('2026-11-01'),
            endDate: new DateTime('2026-11-01'),
            config: [
                'ad_accounts' => [['id' => '8266857248', 'enabled' => true]],
                'cache_chunk_size' => '1 week',
                'AD_ACCOUNT' => [
                    'campaign_metrics' => true,
                    'pmax_network_metrics' => true,
                    'pmax_placement_metrics' => true,
                    'hourly_metrics' => true,
                ],
            ]
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertArrayHasKey('base', $seenPasses);
        $this->assertArrayHasKey('pmax_network', $seenPasses);
        $this->assertArrayHasKey('pmax_placement', $seenPasses);
        $this->assertArrayHasKey('hourly', $seenPasses);
        $this->assertSame(1, $seenPasses['pmax_placement']); // impressions only
    }

    public function testSyncExecutesPhase2ConversionActionAndGeographicPasses(): void
    {
        $mockApi = $this->createMock(GoogleAdsApi::class);

        $mockApi->method('getConversionActionMetrics')
            ->willReturn([
                'results' => [[
                    'campaign' => ['id' => '700', 'advertisingChannelType' => 'PERFORMANCE_MAX'],
                    'metrics' => ['conversions' => '3', 'conversionsValue' => '150'],
                    'segments' => [
                        'date' => '2026-11-01',
                        'conversionActionName' => 'Lead Form',
                        'conversionActionCategory' => 'SUBMIT_LEAD_FORM',
                    ],
                ]],
            ]);

        $mockApi->method('getGeographicMetrics')
            ->willReturnCallback(function (
                string $customerId,
                string $startDate,
                string $endDate,
                array $metrics = [],
                array $segments = [],
                bool $includeRegion = false,
                bool $includeCity = false
            ): array {
                $this->assertTrue($includeRegion);
                $this->assertTrue($includeCity);
                return [
                    'results' => [[
                        'campaign' => ['id' => '700'],
                        'geographicView' => ['countryCriterionId' => '2840', 'locationType' => 'LOCATION_OF_PRESENCE'],
                        'metrics' => ['costMicros' => '1500000', 'clicks' => '8'],
                        'segments' => [
                            'date' => '2026-11-01',
                            'geoTargetRegion' => 'geoTargetConstants/21137',
                            'geoTargetCity' => 'geoTargetConstants/1013962',
                        ],
                    ]],
                ];
            });

        $mockApi->method('getMetricsForLevel')
            ->willReturnCallback(function (
                string $customerId,
                string $level,
                string $startDate,
                string $endDate,
                array $metrics,
                array $segments = [],
                string $where = ''
            ): array {
                if (in_array('segments.conversion_action_name', $segments, true)) {
                    return [
                        'results' => [[
                            'campaign' => ['id' => '700', 'advertisingChannelType' => 'PERFORMANCE_MAX'],
                            'metrics' => ['conversions' => '3', 'conversionsValue' => '150'],
                            'segments' => [
                                'date' => '2026-11-01',
                                'conversionActionName' => 'Lead Form',
                                'conversionActionCategory' => 'SUBMIT_LEAD_FORM',
                            ],
                        ]],
                    ];
                }

                if ($level === 'geographic') {
                    $this->assertContains('segments.geo_target_region', $segments);
                    $this->assertContains('segments.geo_target_city', $segments);
                    return [
                        'results' => [[
                            'campaign' => ['id' => '700'],
                            'geographicView' => ['countryCriterionId' => '2840', 'locationType' => 'LOCATION_OF_PRESENCE'],
                            'metrics' => ['costMicros' => '1500000', 'clicks' => '8'],
                            'segments' => [
                                'date' => '2026-11-01',
                                'geoTargetRegion' => 'geoTargetConstants/21137',
                                'geoTargetCity' => 'geoTargetConstants/1013962',
                            ],
                        ]],
                    ];
                }

                return [
                    'results' => [[
                        'campaign' => ['id' => '700', 'advertisingChannelType' => 'PERFORMANCE_MAX'],
                        'metrics' => ['costMicros' => '1500000', 'clicks' => '8', 'conversions' => '3'],
                        'segments' => ['date' => '2026-11-01', 'device' => 'DESKTOP'],
                    ]],
                ];
            });

        $mockAuth = $this->createMock(AuthProviderInterface::class);
        $mockAuth->method('hasCredentials')->willReturn(true);

        $driver = new GoogleAdsDriver(null, new \Psr\Log\NullLogger());
        $driver->setAuthProvider($mockAuth);
        $driver->setApi($mockApi);

        $seenPasses = [];
        $driver->setDataProcessor(function ($collection) use (&$seenPasses) {
            foreach ($collection as $entity) {
                $pass = 'base';
                foreach ($entity->dimensions ?? [] as $d) {
                    if (($d['dimensionKey'] ?? null) === 'report_pass') {
                        $pass = $d['dimensionValue'];
                    }
                }
                $seenPasses[$pass] = ($seenPasses[$pass] ?? 0) + 1;
            }
            return ['metrics' => $collection->count(), 'rows' => 1, 'duplicates' => 0];
        });

        $response = $driver->sync(
            startDate: new DateTime('2026-11-01'),
            endDate: new DateTime('2026-11-01'),
            config: [
                'ad_accounts' => [['id' => '8266857248', 'enabled' => true]],
                'cache_chunk_size' => '1 week',
                'AD_ACCOUNT' => [
                    'campaign_metrics' => true,
                    'conversion_action_metrics' => true,
                    'geographic_metrics' => true,
                    'geographic_include_region' => true,
                    'geographic_include_city' => true,
                ],
            ]
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertArrayHasKey('base', $seenPasses);
        $this->assertArrayHasKey('conversion_action', $seenPasses);
        $this->assertArrayHasKey('geographic', $seenPasses);
        $this->assertSame(2, $seenPasses['conversion_action']); // conversions + conversion_value only
    }

    public function testSyncExecutesPhase3SearchInsightAndPmaxAssetPassesWithDateScopedMetrics(): void
    {
        $mockApi = $this->createMock(GoogleAdsApi::class);

        $mockApi->method('getConversionActionMetrics')
            ->willReturn([
                'results' => [[
                    'campaign' => ['id' => '700', 'advertisingChannelType' => 'PERFORMANCE_MAX'],
                    'metrics' => ['conversions' => '3', 'conversionsValue' => '150'],
                    'segments' => [
                        'date' => '2026-11-01',
                        'conversionActionName' => 'Lead Form',
                        'conversionActionCategory' => 'SUBMIT_LEAD_FORM',
                    ],
                ]],
            ]);

        $mockApi->method('getGeographicMetrics')
            ->willReturnCallback(function (
                string $customerId,
                string $startDate,
                string $endDate,
                array $metrics = [],
                array $segments = [],
                bool $includeRegion = false,
                bool $includeCity = false
            ): array {
                $this->assertTrue($includeRegion);
                $this->assertTrue($includeCity);
                return [
                    'results' => [[
                        'campaign' => ['id' => '700'],
                        'geographicView' => ['countryCriterionId' => '2840', 'locationType' => 'LOCATION_OF_PRESENCE'],
                        'metrics' => ['costMicros' => '1500000', 'clicks' => '8'],
                        'segments' => [
                            'date' => '2026-11-01',
                            'geoTargetRegion' => 'geoTargetConstants/21137',
                            'geoTargetCity' => 'geoTargetConstants/1013962',
                        ],
                    ]],
                ];
            });

        $mockApi->method('getCampaigns')
            ->willReturn([
                'results' => [[
                    'campaign' => ['id' => '700', 'advertisingChannelType' => 'PERFORMANCE_MAX'],
                ]],
            ]);

        $mockApi->method('getCampaignSearchTermInsights')
            ->willReturnCallback(function (
                string $customerId,
                string $startDate,
                string $endDate,
                array $metrics = [],
                string $where = ''
            ): array {
                $this->assertStringContainsString('campaign_search_term_insight.campaign_id = 700', $where);
                return [
                    'results' => [[
                        'campaign' => ['id' => '700'],
                        'campaignSearchTermInsight' => ['id' => '1', 'categoryLabel' => 'running shoes'],
                        'metrics' => ['clicks' => '15', 'impressions' => '300', 'conversions' => '2', 'conversionsValue' => '90'],
                        'segments' => ['date' => '2026-11-01'],
                    ]],
                ];
            });

        $mockApi->method('getAssetGroupAssetMetrics')
            ->willReturn([
                'results' => [[
                    'campaign' => ['id' => '700'],
                    'assetGroup' => ['id' => '901'],
                    'assetGroupAsset' => ['fieldType' => 'HEADLINE', 'performanceLabel' => 'BEST'],
                    'asset' => ['id' => '801', 'name' => 'Best Shoes', 'type' => 'TEXT'],
                    'metrics' => ['impressions' => '450', 'clicks' => '20', 'conversions' => '1', 'conversionsValue' => '50'],
                    'segments' => ['date' => '2026-11-01'],
                ]],
            ]);

        $mockApi->method('getMetricsForLevel')
            ->willReturnCallback(function (
                string $customerId,
                string $level,
                string $startDate,
                string $endDate,
                array $metrics,
                array $segments = [],
                string $where = ''
            ): array {
                if ($level === 'pmax_search_insight') {
                    return [
                        'results' => [[
                            'campaign' => ['id' => '700'],
                            'campaignSearchTermInsight' => ['id' => '1', 'categoryLabel' => 'running shoes'],
                            'metrics' => ['clicks' => '15', 'impressions' => '300', 'conversions' => '2', 'conversionsValue' => '90'],
                            'segments' => ['date' => '2026-11-01'],
                        ]],
                    ];
                }

                if ($level === 'pmax_asset') {
                    $this->assertContains('segments.date', $segments);
                    $this->assertContains('metrics.impressions', $metrics);
                    return [
                        'results' => [[
                            'campaign' => ['id' => '700'],
                            'assetGroup' => ['id' => '901'],
                            'assetGroupAsset' => ['fieldType' => 'HEADLINE', 'performanceLabel' => 'BEST'],
                            'asset' => ['id' => '801', 'name' => 'Best Shoes', 'type' => 'TEXT'],
                            'metrics' => ['impressions' => '450', 'clicks' => '20', 'conversions' => '1', 'conversionsValue' => '50'],
                            'segments' => ['date' => '2026-11-01'],
                        ]],
                    ];
                }

                return [
                    'results' => [[
                        'campaign' => ['id' => '700', 'advertisingChannelType' => 'PERFORMANCE_MAX'],
                        'metrics' => ['costMicros' => '1000000', 'clicks' => '20', 'impressions' => '500', 'conversions' => '2'],
                        'segments' => ['date' => '2026-11-01', 'device' => 'DESKTOP'],
                    ]],
                ];
            });

        $mockAuth = $this->createMock(AuthProviderInterface::class);
        $mockAuth->method('hasCredentials')->willReturn(true);

        $driver = new GoogleAdsDriver(null, new \Psr\Log\NullLogger());
        $driver->setAuthProvider($mockAuth);
        $driver->setApi($mockApi);

        $seenPasses = [];
        $driver->setDataProcessor(function ($collection) use (&$seenPasses) {
            foreach ($collection as $entity) {
                $pass = 'base';
                foreach ($entity->dimensions ?? [] as $d) {
                    if (($d['dimensionKey'] ?? null) === 'report_pass') {
                        $pass = $d['dimensionValue'];
                    }
                }
                $seenPasses[$pass] = ($seenPasses[$pass] ?? 0) + 1;
            }
            return ['metrics' => $collection->count(), 'rows' => 1, 'duplicates' => 0];
        });

        $response = $driver->sync(
            startDate: new DateTime('2026-11-01'),
            endDate: new DateTime('2026-11-01'),
            config: [
                'ad_accounts' => [['id' => '8266857248', 'enabled' => true]],
                'cache_chunk_size' => '1 week',
                'AD_ACCOUNT' => [
                    'campaign_metrics' => true,
                    'pmax_search_insight' => true,
                    'pmax_asset' => true,
                ],
            ]
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertArrayHasKey('base', $seenPasses);
        $this->assertSame(4, $seenPasses['pmax_search_insight'] ?? 0);
        $this->assertSame(4, $seenPasses['pmax_asset'] ?? 0);
    }

    public function testUpdateConfigurationPersistsBreakdownFeatureToggles(): void
    {
        $driver = new GoogleAdsDriver(null, new \Psr\Log\NullLogger());
        $updated = $driver->updateConfiguration([
            'enabled' => true,
            'feature_toggles' => [
                'campaigns' => true,
                'adgroups' => true,
                'ads' => true,
                'asset_groups' => true,
                'ad_metrics' => true,
                'pmax_network_metrics' => true,
                'pmax_placement_metrics' => true,
                'conversion_action_metrics' => true,
                'hourly_metrics' => true,
                'geographic_metrics' => true,
                'geographic_include_region' => true,
                'geographic_include_city' => false,
                'pmax_search_insight' => true,
                'pmax_asset' => true,
            ],
            'assets' => ['ad_accounts' => []],
        ], []);

        $adAccountCfg = $updated['channels']['google_ads']['AD_ACCOUNT'] ?? [];
        $this->assertTrue($adAccountCfg['asset_groups'] ?? false);
        $this->assertTrue($adAccountCfg['pmax_network_metrics'] ?? false);
        $this->assertTrue($adAccountCfg['pmax_placement_metrics'] ?? false);
        $this->assertTrue($adAccountCfg['conversion_action_metrics'] ?? false);
        $this->assertTrue($adAccountCfg['hourly_metrics'] ?? false);
        $this->assertTrue($adAccountCfg['geographic_metrics'] ?? false);
        $this->assertTrue($adAccountCfg['geographic_include_region'] ?? false);
        $this->assertFalse($adAccountCfg['geographic_include_city'] ?? true);
        $this->assertTrue($adAccountCfg['pmax_search_insight'] ?? false);
        $this->assertTrue($adAccountCfg['pmax_asset'] ?? false);
    }
}
