<?php

declare(strict_types=1);

namespace pbm\bot;

use pbm\duel\DuelSession;
use pbm\model;
use pocketmine\entity\animation\ArmSwingAnimation;
use pocketmine\entity\Human;
use pocketmine\entity\Location;
use pocketmine\entity\NeverSavedWithChunkEntity;
use pocketmine\entity\Skin;
use pocketmine\math\Vector3;

final class PbmBot extends Human implements NeverSavedWithChunkEntity {
    private const MAX_CRASHES = 3;

    private int $crashes = 0;
    public int $botTick = 0;

    public function __construct(Location $location, Skin $skin, public readonly DuelSession $session) {
        parent::__construct($location, $skin);
        $this->setCanSaveWithChunk(false);
        $this->getHungerManager()->setEnabled(false);
        $this->setNameTagAlwaysVisible(true);
        $this->stepHeight = 0.6;
    }

    public function getName(): string {
        return $this->session->botName;
    }

    protected function entityBaseTick(int $tickDiff = 1): bool {
        $changed = parent::entityBaseTick($tickDiff);
        if ($this->isClosed() || $this->isFlaggedForDespawn()) return $changed;
        $this->botTick += $tickDiff;
        try {
            if (!$this->session->owns($this)) {
                $this->flagForDespawn();
                return $changed;
            }
            $this->session->onBotTick($this);
        } catch (\Throwable $e) {
            $this->crashes++;
            $logger = $this->session->plugin->getLogger();
            $logger->logException($e);
            $logger->warning("[PBM+] bot logic error #" . $this->crashes . " for " . $this->session->owner . ": " . $e->getMessage());
            if ($this->crashes >= self::MAX_CRASHES) $this->session->panic("bot logic kept failing");
        }
        return true;
    }

    public function applyIntent(array $intent, bool $staggered): void {
        $yaw = (float) $intent["yaw"];
        $this->setRotation($yaw, (float) $intent["pitch"]);
        $this->setSprinting((bool) $intent["sprint"]);
        $this->setSneaking(false);

        $speed = $intent["sprint"] ? model::SPRINT_SPEED : model::WALK_SPEED;
        [$vx, $vz] = model::inputToWorld($yaw, (float) $intent["forward"], (float) $intent["strafe"]);
        $len = sqrt($vx * $vx + $vz * $vz);
        if ($len > 1.0) {
            $vx /= $len;
            $vz /= $len;
        }
        $vx *= $speed;
        $vz *= $speed;

        $friction = 1.0 - $this->drag;
        if ($this->onGround) {
            $friction *= $this->getWorld()->getBlockAt((int) floor($this->location->x), (int) floor($this->location->y - 1), (int) floor($this->location->z))->getFrictionFactor();
        }
        $friction = max(0.05, $friction);
        $accel = ($this->onGround && !$staggered) ? 0.55 : 0.06;
        $curX = $this->motion->x * $friction;
        $curZ = $this->motion->z * $friction;
        $newX = $curX + ($vx - $curX) * $accel;
        $newZ = $curZ + ($vz - $curZ) * $accel;
        if (!is_finite($newX) || !is_finite($newZ)) {
            $newX = 0.0;
            $newZ = 0.0;
        }
        $this->setMotion(new Vector3($newX / $friction, $this->motion->y, $newZ / $friction));

        $moving = abs((float) $intent["forward"]) + abs((float) $intent["strafe"]) > 0.3;
        if ($this->onGround && ($intent["jump"] || ($moving && $this->isCollidedHorizontally))) $this->jump();
        if ($intent["swing"]) $this->broadcastAnimation(new ArmSwingAnimation($this));
    }

    public function isCollidedHorizontally(): bool {
        return $this->isCollidedHorizontally;
    }
}
