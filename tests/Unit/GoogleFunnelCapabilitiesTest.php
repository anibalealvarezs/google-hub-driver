<?php

declare(strict_types=1);

namespace Tests\Unit;

use Anibalealvarezs\ApiDriverCore\Enums\CanonicalCampaignObjective;
use Anibalealvarezs\ApiDriverCore\Enums\FunnelRole;
use Anibalealvarezs\ApiDriverCore\Enums\FunnelStage;
use Anibalealvarezs\ApiDriverCore\Interfaces\FunnelCapabilityProviderInterface;
use Anibalealvarezs\GoogleHubDriver\Drivers\GoogleAdsDriver;
use Anibalealvarezs\GoogleHubDriver\Drivers\GoogleAnalyticsDriver;
use Anibalealvarezs\GoogleHubDriver\Drivers\SearchConsoleDriver;
use PHPUnit\Framework\TestCase;

final class GoogleFunnelCapabilitiesTest extends TestCase
{
    public function testSearchConsoleFunnelCapabilities(): void
    {
        $this->assertTrue(is_subclass_of(SearchConsoleDriver::class, FunnelCapabilityProviderInterface::class));
        $this->assertSame([FunnelRole::ORGANIC_SEARCH], SearchConsoleDriver::getFunnelRoles());
        $this->assertFalse(SearchConsoleDriver::supportsObjectiveSplitting());

        $signals = SearchConsoleDriver::getFunnelStageSignals();
        $this->assertSame(['informational'], $signals[FunnelStage::TOFU->value]['query_intent_map']);
        $this->assertTrue($signals[FunnelStage::TOFU->value]['exclude_negative']);
        $this->assertContains('commercial', $signals[FunnelStage::MOFU->value]['query_intent_map']);
        $this->assertSame(['transactional'], $signals[FunnelStage::BOFU->value]['query_intent_map']);
        $this->assertTrue($signals[FunnelStage::BOFU->value]['exclude_negative']);
    }

    public function testGoogleAdsFunnelCapabilities(): void
    {
        $this->assertTrue(is_subclass_of(GoogleAdsDriver::class, FunnelCapabilityProviderInterface::class));
        $this->assertSame([FunnelRole::PAID_MEDIA], GoogleAdsDriver::getFunnelRoles());
        $this->assertTrue(GoogleAdsDriver::supportsObjectiveSplitting());

        $this->assertSame(CanonicalCampaignObjective::AWARENESS, GoogleAdsDriver::mapCampaignObjectiveToCanonical('DISPLAY'));
        $this->assertSame(CanonicalCampaignObjective::SALES, GoogleAdsDriver::mapCampaignObjectiveToCanonical('SEARCH'));
        $this->assertSame(CanonicalCampaignObjective::LEADS, GoogleAdsDriver::mapCampaignObjectiveToCanonical('SEARCH', 'SUBMIT_LEAD_FORM'));
        $this->assertSame(CanonicalCampaignObjective::SALES, GoogleAdsDriver::mapCampaignObjectiveToCanonical('PERFORMANCE_MAX', 'PURCHASE'));
        $this->assertSame(CanonicalCampaignObjective::APP_PROMOTION, GoogleAdsDriver::mapCampaignObjectiveToCanonical('MULTI_CHANNEL'));

        $bridge = GoogleAdsDriver::getIdentityBridgeCapabilities();
        $this->assertTrue($bridge['participates_in_journeys']);
        $this->assertSame('touchpoint', $bridge['role']);
    }

    public function testGoogleAnalyticsFunnelCapabilities(): void
    {
        $this->assertTrue(is_subclass_of(GoogleAnalyticsDriver::class, FunnelCapabilityProviderInterface::class));
        $this->assertSame([FunnelRole::WEB_ANALYTICS], GoogleAnalyticsDriver::getFunnelRoles());
        $this->assertFalse(GoogleAnalyticsDriver::supportsObjectiveSplitting());

        $signals = GoogleAnalyticsDriver::getFunnelStageSignals();
        $this->assertArrayHasKey(FunnelStage::MOFU->value, $signals);
        $this->assertArrayHasKey(FunnelStage::BOFU->value, $signals);
        $this->assertTrue($signals[FunnelStage::BOFU->value]['key_event_dictionary']);

        $bridge = GoogleAnalyticsDriver::getIdentityBridgeCapabilities();
        $this->assertTrue($bridge['participates_in_journeys']);
        $this->assertSame('both', $bridge['role']);
    }
}
