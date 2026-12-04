<?php

declare(strict_types=1);

namespace Anibalealvarezs\GoogleHubDriver\Conversions;

use Anibalealvarezs\ApiDriverCore\Classes\UniversalEntity;
use Carbon\Carbon;
use Doctrine\Common\Collections\ArrayCollection;

class GoogleAdsEntityConvert
{
    /**
     * Convert Google Ads campaign rows into UniversalEntity collection
     *
     * @param array $campaignResults
     * @param string $customerId
     * @return ArrayCollection<int, UniversalEntity>
     */
    public static function campaigns(array $campaignResults, string $customerId): ArrayCollection
    {
        $collection = new ArrayCollection();

        foreach ($campaignResults as $row) {
            $c = $row['campaign'] ?? $row;
            if (empty($c['id'])) {
                continue;
            }

            $entity = new UniversalEntity($c);
            $entity->channel = 'google_ads';
            $entity->category = 'campaign';
            $entity->type = $c['advertisingChannelType'] ?? 'SEARCH';
            $entity->platformId = (string)$c['id'];
            $entity->name = $c['name'] ?? ('Campaign ' . $c['id']);
            $entity->status = $c['status'] ?? 'ENABLED';
            $entity->channeledAccountId = $customerId;
            $entity->startDate = !empty($c['startDateTime']) ? Carbon::parse($c['startDateTime']) : null;
            $entity->endDate = !empty($c['endDateTime']) ? Carbon::parse($c['endDateTime']) : null;
            $entity->data = $c;

            $collection->add($entity);
        }

        return $collection;
    }

    /**
     * Convert Google Ads ad group rows into UniversalEntity collection
     *
     * @param array $adGroupResults
     * @param string $customerId
     * @return ArrayCollection<int, UniversalEntity>
     */
    public static function adGroups(array $adGroupResults, string $customerId): ArrayCollection
    {
        $collection = new ArrayCollection();

        foreach ($adGroupResults as $row) {
            $ag = $row['adGroup'] ?? $row;
            $camp = $row['campaign'] ?? [];
            if (empty($ag['id'])) {
                continue;
            }

            $entity = new UniversalEntity($ag);
            $entity->channel = 'google_ads';
            $entity->category = 'ad_group';
            $entity->type = $ag['type'] ?? 'SEARCH_STANDARD';
            $entity->platformId = (string)$ag['id'];
            $entity->name = $ag['name'] ?? ('AdGroup ' . $ag['id']);
            $entity->status = $ag['status'] ?? 'ENABLED';
            $entity->channeledAccountId = $customerId;
            $entity->channeledCampaignId = (string)($camp['id'] ?? ($ag['campaign'] ?? ''));
            $entity->data = $ag;

            $collection->add($entity);
        }

        return $collection;
    }

    /**
     * Convert Google Ads ad rows into UniversalEntity collection
     *
     * @param array $adResults
     * @param string $customerId
     * @return ArrayCollection<int, UniversalEntity>
     */
    public static function ads(array $adResults, string $customerId): ArrayCollection
    {
        $collection = new ArrayCollection();

        foreach ($adResults as $row) {
            $adGroupAd = $row['adGroupAd'] ?? [];
            $ad = $adGroupAd['ad'] ?? ($row['ad'] ?? $row);
            $camp = $row['campaign'] ?? [];
            $adGroup = $row['adGroup'] ?? [];
            if (empty($ad['id'])) {
                continue;
            }

            $entity = new UniversalEntity($ad);
            $entity->channel = 'google_ads';
            $entity->category = 'ad';
            $entity->type = $ad['type'] ?? 'RESPONSIVE_SEARCH_AD';
            $entity->platformId = (string)$ad['id'];
            $entity->name = $ad['name'] ?? ('Ad ' . $ad['id']);
            $entity->status = $adGroupAd['status'] ?? ($ad['status'] ?? 'ENABLED');
            $entity->channeledAccountId = $customerId;
            $entity->channeledCampaignId = (string)($camp['id'] ?? '');
            $entity->channeledAdGroupId = (string)($adGroup['id'] ?? '');
            $entity->data = array_merge($ad, ['final_urls' => $ad['finalUrls'] ?? []]);

            $collection->add($entity);
        }

        return $collection;
    }

    /**
     * Convert Google Ads PMax asset_group rows into UniversalEntity collection.
     * Uses explicit platformId namespace "asset_group:{id}" and type "ASSET_GROUP"
     * to prevent collisions with numeric ad_group IDs in channeled_ad_groups.
     *
     * @param array $assetGroupResults
     * @param string $customerId
     * @return ArrayCollection<int, UniversalEntity>
     */
    public static function assetGroups(array $assetGroupResults, string $customerId): ArrayCollection
    {
        $collection = new ArrayCollection();

        foreach ($assetGroupResults as $row) {
            $ag = $row['assetGroup'] ?? $row['asset_group'] ?? $row;
            $camp = $row['campaign'] ?? [];
            if (empty($ag['id'])) {
                continue;
            }

            $rawId = (string)$ag['id'];
            $entity = new UniversalEntity($ag);
            $entity->channel = 'google_ads';
            $entity->category = 'ad_group';
            $entity->type = 'ASSET_GROUP';
            $entity->platformId = 'asset_group:' . $rawId;
            $entity->name = $ag['name'] ?? ('Asset Group ' . $rawId);
            $entity->status = $ag['status'] ?? 'ENABLED';
            $entity->channeledAccountId = $customerId;
            $entity->channeledCampaignId = (string)($camp['id'] ?? '');
            $entity->data = array_merge($ag, ['asset_group_raw_id' => $rawId, 'is_asset_group' => true]);

            $collection->add($entity);
        }

        return $collection;
    }

    /**
     * Convert Google Ads PMax asset_group_asset rows into creative/ad entity links.
     * Uses explicit platformId namespace "asset_group_asset:{assetGroupId}:{assetId}:{fieldType}"
     * and links to parent "asset_group:{assetGroupId}" so relationships persist once per syncEntities().
     *
     * @param array $assetGroupAssetResults
     * @param string $customerId
     * @return ArrayCollection<int, UniversalEntity>
     */
    public static function assetGroupAssets(array $assetGroupAssetResults, string $customerId): ArrayCollection
    {
        $collection = new ArrayCollection();

        foreach ($assetGroupAssetResults as $row) {
            $ag = $row['assetGroup'] ?? $row['asset_group'] ?? [];
            $aga = $row['assetGroupAsset'] ?? $row['asset_group_asset'] ?? [];
            $asset = $row['asset'] ?? [];
            $camp = $row['campaign'] ?? [];

            $agId = (string)($ag['id'] ?? '');
            $assetId = (string)($asset['id'] ?? '');
            if ($agId === '' || $assetId === '') {
                continue;
            }

            $fieldType = strtoupper((string)($aga['fieldType'] ?? $aga['field_type'] ?? 'UNKNOWN'));
            $perfLabel = strtoupper((string)($aga['performanceLabel'] ?? $aga['performance_label'] ?? 'UNKNOWN'));

            $entity = new UniversalEntity($row);
            $entity->channel = 'google_ads';
            $entity->category = 'ad';
            $entity->type = $fieldType;
            $entity->platformId = "asset_group_asset:{$agId}:{$assetId}:{$fieldType}";
            $entity->name = (string)($asset['name'] ?? ("Asset {$assetId} ({$fieldType})"));
            $entity->status = (string)($aga['status'] ?? 'ENABLED');
            $entity->channeledAccountId = $customerId;
            $entity->channeledCampaignId = (string)($camp['id'] ?? '');
            $entity->channeledAdGroupId = 'asset_group:' . $agId;
            $entity->data = [
                'asset_group_id'    => $agId,
                'asset_id'          => $assetId,
                'asset_name'        => $asset['name'] ?? null,
                'asset_type'        => $asset['type'] ?? null,
                'field_type'        => $fieldType,
                'performance_label' => $perfLabel,
                'is_pmax_asset'     => true,
            ];

            $collection->add($entity);
        }

        return $collection;
    }
}
