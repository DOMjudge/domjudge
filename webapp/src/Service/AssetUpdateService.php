<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\AssetEntityInterface;
use Symfony\Component\Filesystem\Filesystem;

readonly class AssetUpdateService
{
    public function __construct(
        protected DOMJudgeService $dj,
        protected EventLogService $eventLog,
        protected ScoreboardRenderCache $renderCache,
    ) {}

    /**
     * Update assets for the given entity.
     */
    public function updateAssets(AssetEntityInterface $entity): void
    {
        $fs = new Filesystem();
        $changed = false;

        foreach ($entity->getAssetProperties() as $assetProperty) {
            $assetPaths = [];
            foreach (DOMJudgeService::MIMETYPE_TO_EXTENSION as $mimetype => $extension) {
                $assetPaths[$mimetype] = $this->dj->fullAssetPath($entity, $assetProperty, $extension);
            }
            if ($entity->isClearAsset($assetProperty)) {
                foreach ($assetPaths as $assetPath) {
                    if (file_exists($assetPath)) {
                        if (unlink($assetPath)) {
                            $changed = true;
                        }
                    }
                }
            } elseif ($entity->getAssetFile($assetProperty)) {
                $assetPath = $assetPaths[$entity->getAssetFile($assetProperty)->getMimeType()];
                $fs->copy($entity->getAssetFile($assetProperty)->getRealPath(), $assetPath);
                $changed = true;
            }
        }
        if ($changed) {
            $this->renderCache->invalidate();
        }
    }
}
