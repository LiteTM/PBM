<?php

declare(strict_types=1);

namespace pbm\duel;

use pbm\bot\PbmBot;
use pbm\model;
use pbm\PBM;
use pbm\training\TrainingRecorder;
use pocketmine\entity\animation\HurtAnimation;
use pocketmine\entity\Location;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\utils\Config;
use pocketmine\utils\TextFormat as TF;
use pocketmine\world\sound\EntityAttackSound;
use pocketmine\world\World;

final class DuelSession {
    public const MODE_NAMES = [model::SUMO => "Sumo", model::CLASSIC => "Classic", model::MIDFIGHT => "Midfight"];
    public const KB_PRESETS = [
        "hive" => ["name" => "Hive Sumo", "horizontal" => 0.38, "vertical" => 0.36, "cooldown" => 10],
        "classic" => ["name" => "Classic Sumo", "horizontal" => 0.4, "vertical" => 0.4, "cooldown" => 10],
        "custom" => ["name" => "Custom"],
    ];

    private const STATE_IDLE = 0;
    private const STATE_COUNTDOWN = 1;
    private const STATE_FIGHTING = 2;

    private const SPAWN_DISTANCE = 5.0;
    private const MAX_DUEL_DISTANCE = 48.0;
    private const FALL_LIMIT = 2.0;
    private const TIME_LIMIT_TICKS = 20 * 180;
    private const COUNTDOWN_TICKS = 60;
    private const CLASSIC_HIT = 3.0;
    private const MIDFIGHT_HIT = 1.0;

    public string $botName = "Bot";
    public int $level = model::MEDIUM;
    public string $mode = model::SUMO;
    public bool $training = false;
    public bool $trainingChat = true;
    public bool $paused = false;
    public bool $debug = false;
    public float $ringRadius = 5.0;
    public bool $countdown = true;
    public float $reach = model::REACH;
    public string $kbPreset = "hive";
    public float $kbHorizontal = 0.4;
    public float $kbVertical = 0.4;
    public int $kbCooldown = 10;

    public model $model;
    public ?PbmBot $bot = null;
    public TrainingRecorder $recorder;

    private int $state = self::STATE_IDLE;
    private int $countdownLeft = 0;
    private int $fightTicks = 0;
    private float $startY = 0.0;
    private float $ringX = 0.0;
    private float $ringZ = 0.0;
    private float $playerHealth = 20.0;
    private int $playerHurtUntil = 0;
    private int $botStaggerUntil = 0;
    private int $lastPlayerHitTick = -1000;
    private int $playerCombo = 0;
    private int $botCombo = 0;
    private int $lastNotSprinting = -1000;
    private ?array $pendingReaction = null;
    private int $lastSummaryTick = 0;
    private int $lastDebugTick = 0;

    public function __construct(public readonly PBM $plugin, public readonly string $owner) {
        $this->model = new model();
        $this->recorder = new TrainingRecorder($plugin, $this);
        $this->load();
    }

    public function player(): ?Player {
        return $this->plugin->getServer()->getPlayerExact($this->owner);
    }

    public function owns(PbmBot $bot): bool {
        return $this->bot === $bot && $this->player() !== null;
    }

    public function isFighting(): bool {
        return $this->state === self::STATE_FIGHTING;
    }

    public function hasBot(): bool {
        return $this->bot !== null && !$this->bot->isClosed();
    }

    public function statusText(): string {
        if (!$this->hasBot()) return "no bot";
        if ($this->paused) return "paused";
        return match ($this->state) {
            self::STATE_COUNTDOWN => "starting",
            self::STATE_FIGHTING => "fighting",
            default => "idle",
        };
    }

    public function levelName(): string {
        return $this->training ? "Training" : model::LEVEL_NAMES[$this->level];
    }

    public function knockback(): array {
        $preset = self::KB_PRESETS[$this->kbPreset] ?? self::KB_PRESETS["hive"];
        if ($this->kbPreset !== "custom") return $preset;
        return ["name" => "Custom", "horizontal" => $this->kbHorizontal, "vertical" => $this->kbVertical, "cooldown" => $this->kbCooldown];
    }

    private function dataFile(): string {
        return $this->plugin->getDataFolder() . "players" . DIRECTORY_SEPARATOR . strtolower($this->owner) . ".json";
    }

    private function load(): void {
        try {
            $path = $this->dataFile();
            if (is_file($path)) {
                $data = (new Config($path, Config::JSON))->getAll();
                $s = (array) ($data["settings"] ?? []);
                $this->botName = self::cleanName((string) ($s["name"] ?? "Bot"));
                $level = (int) ($s["level"] ?? model::MEDIUM);
                $this->level = in_array($level, [model::EASY, model::MEDIUM, model::HARD], true) ? $level : model::MEDIUM;
                $this->mode = model::validMode((string) ($s["mode"] ?? model::SUMO));
                $this->training = (bool) ($s["training"] ?? false);
                $this->trainingChat = (bool) ($s["trainingChat"] ?? true);
                $this->debug = (bool) ($s["debug"] ?? (($s["debugTag"] ?? false) || ($s["debugChat"] ?? false)));
                $this->ringRadius = model::clamp((float) ($s["ringRadius"] ?? 5.0), 3.0, 10.0);
                $this->countdown = (bool) ($s["countdown"] ?? true);
                $this->reach = model::clamp((float) ($s["reach"] ?? model::REACH), model::MIN_REACH, model::MAX_REACH);
                $preset = (string) ($s["kbPreset"] ?? "hive");
                $this->kbPreset = isset(self::KB_PRESETS[$preset]) ? $preset : "hive";
                $this->kbHorizontal = model::clamp((float) ($s["kbHorizontal"] ?? 0.4), 0.0, 1.5);
                $this->kbVertical = model::clamp((float) ($s["kbVertical"] ?? 0.4), 0.0, 1.5);
                $this->kbCooldown = (int) model::clamp((int) ($s["kbCooldown"] ?? 10), 0, 20);
                $this->model->importLearned((array) ($data["learned"] ?? []));
                $this->model->importMemory((array) ($data["memory"] ?? []));
            }
        } catch (\Throwable $e) {
            $this->plugin->getLogger()->warning("Could not load data for {$this->owner}: " . $e->getMessage());
        }
        $this->applySettings();
    }

    public function save(): void {
        try {
            $dir = dirname($this->dataFile());
            if (!is_dir($dir)) mkdir($dir, 0777, true);
            $cfg = new Config($this->dataFile(), Config::JSON);
            $cfg->setAll([
                "settings" => [
                    "name" => $this->botName, "level" => $this->level, "mode" => $this->mode, "training" => $this->training,
                    "trainingChat" => $this->trainingChat, "debug" => $this->debug, "ringRadius" => $this->ringRadius,
                    "countdown" => $this->countdown, "reach" => $this->reach, "kbPreset" => $this->kbPreset,
                    "kbHorizontal" => $this->kbHorizontal, "kbVertical" => $this->kbVertical, "kbCooldown" => $this->kbCooldown,
                ],
                "learned" => $this->model->exportLearned(),
                "memory" => $this->model->exportMemory(),
            ]);
            $cfg->save();
        } catch (\Throwable $e) {
            $this->plugin->getLogger()->warning("Could not save data for {$this->owner}: " . $e->getMessage());
        }
    }

    public static function cleanName(string $name): string {
        $name = preg_replace('/[^A-Za-z0-9_ ]/', "", trim(TF::clean($name))) ?? "";
        return $name === "" ? "Bot" : mb_substr($name, 0, 16);
    }

    public function applySettings(): void {
        $this->model->setMode($this->mode);
        $this->model->setLevel($this->level);
        $this->model->setTraining($this->training);
        $this->model->setReach($this->reach);
        $this->refreshNameTag();
    }

    public function startDuel(Player $p, string $mode): void {
        $this->mode = model::validMode($mode);
        $this->applySettings();
        $this->despawnBot();

        $loc = $p->getLocation();
        $dir = $p->getDirectionVector();
        $h = sqrt($dir->x ** 2 + $dir->z ** 2);
        $dx = $h > 0.01 ? $dir->x / $h : 0.0;
        $dz = $h > 0.01 ? $dir->z / $h : 1.0;
        $spawn = new Vector3($loc->x + $dx * self::SPAWN_DISTANCE, $loc->y, $loc->z + $dz * self::SPAWN_DISTANCE);
        $yaw = model::yawTo($spawn->x, $spawn->z, $loc->x, $loc->z);

        $bot = new PbmBot(Location::fromObject($spawn, $loc->getWorld(), $yaw, 0.0), $p->getSkin(), $this);
        $this->bot = $bot;
        $this->equip($bot);
        $bot->spawnToAll();

        $this->startY = $loc->y;
        $this->ringX = ($loc->x + $spawn->x) / 2.0;
        $this->ringZ = ($loc->z + $spawn->z) / 2.0;
        $this->playerHealth = 20.0;
        $this->playerCombo = 0;
        $this->botCombo = 0;
        $this->fightTicks = 0;
        $this->playerHurtUntil = 0;
        $this->paused = false;
        $this->model->onRoundStart($bot->botTick);
        $this->state = $this->countdown ? self::STATE_COUNTDOWN : self::STATE_FIGHTING;
        $this->countdownLeft = $this->countdown ? self::COUNTDOWN_TICKS : 0;
        $this->refreshNameTag();

        $p->sendMessage(PBM::PREFIX . self::MODE_NAMES[$this->mode] . " vs " . $this->botName . " (" . $this->levelName() . ", beta). You take no damage.");
        if ($this->training) $this->recorder->roundEvent("round_start", ["mode" => $this->mode, "bot" => $this->botName]);
    }

    private function equip(PbmBot $bot): void {
        $inv = $bot->getInventory();
        $armor = $bot->getArmorInventory();
        $armor->clearAll();
        if ($this->mode === model::CLASSIC) {
            $inv->setItemInHand(VanillaItems::DIAMOND_SWORD());
            $armor->setHelmet(VanillaItems::IRON_HELMET());
            $armor->setChestplate(VanillaItems::IRON_CHESTPLATE());
            $armor->setLeggings(VanillaItems::IRON_LEGGINGS());
            $armor->setBoots(VanillaItems::IRON_BOOTS());
        } else {
            $inv->setItemInHand(VanillaItems::AIR());
        }
        $bot->setMaxHealth(20);
        $bot->setHealth(20.0);
    }

    public function onBotTick(PbmBot $bot): void {
        $p = $this->player();
        if ($p === null || !$p->isOnline()) {
            $this->destroy();
            return;
        }
        if ($p->getWorld() !== $bot->getWorld() || $p->getPosition()->distance($bot->getPosition()) > self::MAX_DUEL_DISTANCE) {
            if ($this->state !== self::STATE_IDLE) $this->finish(null, "you left the duel area");
            $this->idleLook($bot, $p);
            return;
        }
        $tick = $bot->botTick;

        if ($this->state === self::STATE_COUNTDOWN) {
            $this->idleLook($bot, $p);
            if ($this->countdownLeft % 20 === 0) $p->sendTitle(TF::YELLOW . (int) ($this->countdownLeft / 20), TF::WHITE . "vs " . $this->botName, 0, 22, 0);
            if (--$this->countdownLeft <= 0) {
                $this->state = self::STATE_FIGHTING;
                $this->model->onRoundStart($tick);
                $p->sendTitle(TF::YELLOW . "Fight!", "", 0, 15, 5);
            }
            return;
        }

        if ($this->state !== self::STATE_FIGHTING || $this->paused) {
            $this->idleLook($bot, $p);
            if ($this->debug) $this->refreshNameTag();
            return;
        }

        $this->fightTicks++;
        if ($this->checkEnd($p, $bot)) return;
        if (!$p->isSprinting()) $this->lastNotSprinting = $tick;
        $this->resolveReaction($p, $tick);

        $intent = $this->model->think($this->botState($bot), $this->playerState($p, $tick), $this->worldState($bot), $tick);
        $bot->applyIntent($intent, $tick < $this->botStaggerUntil);
        if ($intent["attack"]) $this->botAttack($bot, $p, $tick);

        if ($this->training) {
            $facts = $this->model->observeTarget($this->observation($p), ["x" => $bot->getPosition()->x, "z" => $bot->getPosition()->z]);
            $this->recorder->observeTick($p, $bot, $tick, $facts);
            if ($this->trainingChat && $facts !== [] && $tick - $this->lastSummaryTick >= 40) {
                $this->lastSummaryTick = $tick;
                $this->recorder->chat(model::describe($facts));
            }
        }
        if ($this->debug && $tick - $this->lastDebugTick >= 20) {
            $this->lastDebugTick = $tick;
            $p->sendMessage(PBM::PREFIX . $this->model->debugLine());
        }
        if ($this->debug || $tick % 10 === 0) $this->refreshNameTag();
        $this->sendHud($p);
    }

    private function idleLook(PbmBot $bot, Player $p): void {
        $bot->setMotion(new Vector3(0.0, $bot->getMotion()->y, 0.0));
        $yaw = model::yawTo($bot->getPosition()->x, $bot->getPosition()->z, $p->getPosition()->x, $p->getPosition()->z);
        $cur = $bot->getLocation()->yaw;
        $bot->setRotation(model::wrapDegrees($cur + model::clamp(model::wrapDegrees($yaw - $cur), -8.0, 8.0)), 0.0);
        $bot->setSprinting(false);
    }

    private function botState(PbmBot $bot): array {
        $pos = $bot->getPosition();
        $loc = $bot->getLocation();
        return [
            "x" => $pos->x, "y" => $pos->y, "z" => $pos->z, "yaw" => $loc->yaw, "pitch" => $loc->pitch, "vy" => $bot->getMotion()->y,
            "onGround" => $bot->isOnGround(), "health" => $bot->getHealth(), "maxHealth" => (float) $bot->getMaxHealth(),
            "hurtTicks" => max(0, $this->botStaggerUntil - $bot->botTick), "collidedH" => $bot->isCollidedHorizontally(),
        ];
    }

    private function playerState(Player $p, int $tick): array {
        $pos = $p->getPosition();
        $loc = $p->getLocation();
        return [
            "x" => $pos->x, "y" => $pos->y, "z" => $pos->z, "yaw" => $loc->yaw, "pitch" => $loc->pitch,
            "onGround" => $p->isOnGround(), "sprinting" => $p->isSprinting(), "sneaking" => $p->isSneaking(),
            "health" => $this->mode === model::SUMO ? 20.0 : $this->playerHealth, "maxHealth" => 20.0,
            "hurtTicks" => max(0, $this->playerHurtUntil - $tick),
        ];
    }

    private function worldState(PbmBot $bot): array {
        $world = $bot->getWorld();
        $floorY = (int) floor($this->startY - 0.5);
        $feetY = (int) floor($bot->getPosition()->y + 0.01);
        return [
            "ringX" => $this->ringX,
            "ringZ" => $this->ringZ,
            "ringRadius" => $this->mode === model::SUMO ? $this->ringRadius : 0.0,
            "groundAt" => fn(float $x, float $z): bool => self::groundAt($world, $x, $z, $floorY),
            "pathAt" => fn(float $x, float $z): int => self::pathAt($world, $x, $z, $feetY),
        ];
    }

    private static function groundAt(World $world, float $x, float $z, int $floorY): bool {
        if (!$world->isLoaded()) return true;
        $bx = (int) floor($x);
        $bz = (int) floor($z);
        if (!$world->isChunkLoaded($bx >> 4, $bz >> 4)) return false;
        return $world->getBlockAt($bx, $floorY, $bz)->isSolid() || $world->getBlockAt($bx, $floorY - 1, $bz)->isSolid();
    }

    private static function pathAt(World $world, float $x, float $z, int $feetY): int {
        if (!$world->isLoaded()) return model::PATH_CLEAR;
        $bx = (int) floor($x);
        $bz = (int) floor($z);
        if (!$world->isChunkLoaded($bx >> 4, $bz >> 4)) return model::PATH_WALL;
        $feet = $world->getBlockAt($bx, $feetY, $bz)->isSolid();
        $head = $world->getBlockAt($bx, $feetY + 1, $bz)->isSolid();
        $above = $world->getBlockAt($bx, $feetY + 2, $bz)->isSolid();
        if ($feet) return ($head || $above) ? model::PATH_WALL : model::PATH_STEP;
        if ($head) return model::PATH_WALL;
        $below = $world->getBlockAt($bx, $feetY - 1, $bz)->isSolid() || $world->getBlockAt($bx, $feetY - 2, $bz)->isSolid();
        return $below ? model::PATH_CLEAR : model::PATH_DROP;
    }

    public function observation(Player $p): array {
        $pos = $p->getPosition();
        return [
            "x" => $pos->x, "y" => $pos->y, "z" => $pos->z, "yaw" => $p->getLocation()->yaw, "pitch" => $p->getLocation()->pitch,
            "onGround" => $p->isOnGround(), "sprinting" => $p->isSprinting(), "sneaking" => $p->isSneaking(),
            "edgeDistance" => $this->mode === model::SUMO ? $this->edgeDistance($pos->x, $pos->z) : 99.0,
        ];
    }

    public function edgeDistance(float $x, float $z): float {
        return $this->ringRadius - model::horizontal($x - $this->ringX, $z - $this->ringZ);
    }

    public function ringInfo(): array {
        return ["x" => $this->ringX, "z" => $this->ringZ, "radius" => $this->ringRadius, "startY" => $this->startY];
    }

    private static function eyeToHitbox(Vector3 $eye, Player|PbmBot $target): float {
        $bb = $target->getBoundingBox();
        $closest = new Vector3(max($bb->minX, min($eye->x, $bb->maxX)), max($bb->minY, min($eye->y, $bb->maxY)), max($bb->minZ, min($eye->z, $bb->maxZ)));
        return $eye->distance($closest);
    }

    private function botAttack(PbmBot $bot, Player $p, int $tick): void {
        if ($tick < $this->playerHurtUntil) {
            $this->model->onAttackRejected("hurt-time");
            return;
        }
        if (self::eyeToHitbox($bot->getEyePos(), $p) > $this->model->reach()) {
            $this->model->onAttackRejected("reach");
            return;
        }

        $kb = $this->knockback();
        $dx = $p->getPosition()->x - $bot->getPosition()->x;
        $dz = $p->getPosition()->z - $bot->getPosition()->z;
        $p->knockBack($dx, $dz, $kb["horizontal"], $kb["vertical"]);
        $p->broadcastAnimation(new HurtAnimation($p), [$p, ...$p->getViewers()]);
        $p->getWorld()->addSound($p->getPosition(), new EntityAttackSound());
        $this->playerHurtUntil = $tick + $kb["cooldown"];
        $this->model->onBotHitTarget($tick);
        $this->botCombo++;
        $this->playerCombo = 0;

        $damage = match ($this->mode) {
            model::CLASSIC => self::CLASSIC_HIT,
            model::MIDFIGHT => self::MIDFIGHT_HIT,
            default => 0.0,
        };
        $this->playerHealth = max(0.0, $this->playerHealth - $damage);
        $this->pendingReaction = ["tick" => $tick, "y" => $p->getPosition()->y, "edge" => $this->edgeDistance($p->getPosition()->x, $p->getPosition()->z)];
        if ($this->training) {
            $len = max(0.0001, sqrt($dx * $dx + $dz * $dz));
            $this->recorder->event("hit_received", [
                "damage" => $damage, "kbDirX" => round($dx / $len, 3), "kbDirZ" => round($dz / $len, 3),
                "kbStrength" => $kb["horizontal"], "kbVertical" => $kb["vertical"], "botCombo" => $this->botCombo, "playerVirtualHp" => round($this->playerHealth, 1),
            ], "Bot hit you" . ($this->botCombo > 1 ? " (combo " . $this->botCombo . ")" : ""));
        }
    }

    private function resolveReaction(Player $p, int $tick): void {
        if ($this->pendingReaction === null) return;
        $r = $this->pendingReaction;
        $elapsed = $tick - $r["tick"];
        if ($elapsed < 4) return;
        $this->pendingReaction = null;
        $jumped = !$p->isOnGround() && $p->getPosition()->y - $r["y"] > 0.3;
        $edgeNow = $this->edgeDistance($p->getPosition()->x, $p->getPosition()->z);
        $pushed = $edgeNow < $r["edge"] - 0.3;
        if ($this->mode === model::SUMO) $this->model->noteEdgeEvent($pushed);
        if (!$this->training) return;
        $this->model->learnPlayerReaction($jumped, $elapsed, $pushed);
        if ($pushed) $this->recorder->event("ring_push", ["by" => "bot", "edgeBefore" => round($r["edge"], 2), "edgeAfter" => round($edgeNow, 2)], "Pushed towards the edge (" . round($edgeNow, 1) . " blocks left)");
        if ($jumped) $this->recorder->event("jump_reset", ["who" => "player", "ticksAfterHit" => $elapsed], "You jump-reset");
    }

    public function onPlayerHitBot(EntityDamageByEntityEvent $event, PbmBot $bot, Player $p): void {
        if ($this->state !== self::STATE_FIGHTING || $this->paused) {
            $event->cancel();
            return;
        }
        $kb = $this->knockback();
        $event->setKnockBack($kb["horizontal"]);
        $event->setVerticalKnockBackLimit($kb["vertical"]);
        $event->setAttackCooldown($kb["cooldown"]);
        if ($this->mode === model::SUMO) $event->setBaseDamage(0.0);
        elseif ($this->mode === model::MIDFIGHT) $event->setBaseDamage(self::MIDFIGHT_HIT);

        $tick = $bot->botTick;
        $since = $tick - $this->lastPlayerHitTick;
        $this->lastPlayerHitTick = $tick;
        $this->playerCombo++;
        $this->botCombo = 0;
        $critical = $event->getModifier(EntityDamageEvent::MODIFIER_CRITICAL) > 0;
        $wtap = $p->isSprinting() && $tick - $this->lastNotSprinting <= 6;
        $hitDistance = self::eyeToHitbox($p->getEyePos(), $bot);
        $this->botStaggerUntil = $tick + 3;
        $this->model->onBotHurt($tick);
        $this->model->noteClickRate($since > 0 ? 20.0 / $since : 0.0);
        if ($this->training) {
            $this->model->learnPlayerHit($since, $this->playerCombo, $critical, $wtap, $hitDistance);
            $dx = $bot->getPosition()->x - $p->getPosition()->x;
            $dz = $bot->getPosition()->z - $p->getPosition()->z;
            $len = max(0.0001, sqrt($dx * $dx + $dz * $dz));
            $this->recorder->event("hit_dealt", [
                "damage" => round($event->getFinalDamage(), 2), "cause" => "attack", "critical" => $critical ? 1 : 0,
                "ticksSinceLastHit" => $since > 900 ? -1 : $since, "combo" => $this->playerCombo, "wtap" => $wtap ? 1 : 0, "reach" => round($hitDistance, 2),
                "kbDirX" => round($dx / $len, 3), "kbDirZ" => round($dz / $len, 3), "kbStrength" => $kb["horizontal"], "kbVertical" => $kb["vertical"],
            ], "You hit from " . round($hitDistance, 2) . " blocks" . ($critical ? ", crit" : "") . ($this->playerCombo > 1 ? ", combo " . $this->playerCombo : ""));
        }
        if ($this->mode !== model::SUMO && $event->getFinalDamage() >= $bot->getHealth()) {
            $event->cancel();
            $this->finish(true, "you beat the bot");
        }
    }

    private function checkEnd(Player $p, PbmBot $bot): bool {
        if ($this->mode === model::SUMO) {
            if ($p->getPosition()->y < $this->startY - self::FALL_LIMIT) {
                if ($this->training) $this->recorder->event("ring_fall", ["who" => "player"], "You fell off");
                $this->finish(false, "you fell off");
                return true;
            }
            if ($bot->getPosition()->y < $this->startY - self::FALL_LIMIT) {
                if ($this->training) $this->recorder->event("ring_fall", ["who" => "bot"], "The bot fell off");
                $this->finish(true, "the bot fell off");
                return true;
            }
        } elseif ($this->playerHealth <= 0.0) {
            $this->finish(false, "out of health");
            return true;
        }
        if ($this->fightTicks > self::TIME_LIMIT_TICKS) {
            $this->finish(null, "time ran out");
            return true;
        }
        return false;
    }

    public function finish(?bool $playerWon, string $reason): void {
        if ($this->state === self::STATE_IDLE) return;
        $this->state = self::STATE_IDLE;
        $this->model->onRoundEnd($playerWon === null ? null : !$playerWon);
        $p = $this->player();
        if ($p !== null) {
            $result = $playerWon === null ? "Draw" : ($playerWon ? "Victory" : "Defeat");
            $p->sendTitle(TF::WHITE . $result, TF::WHITE . $reason, 5, 50, 10);
            $p->sendMessage(PBM::PREFIX . $result . ": " . $reason . ".");
            if ($this->debug) {
                $t = $this->model->telemetry();
                $p->sendMessage(PBM::PREFIX . "Bot: " . $t["hitsLanded"] . " hits from " . $t["clicks"] . " clicks, " . $t["inReachPct"] . "% in reach, " . $t["autojumps"] . " autojumps");
            }
        }
        if ($this->training) {
            $this->recorder->roundEvent("round_end", [
                "winner" => $playerWon === null ? "none" : ($playerWon ? "player" : "bot"),
                "loser" => $playerWon === null ? "none" : ($playerWon ? "bot" : "player"),
                "draw" => $playerWon === null ? 1 : 0, "reason" => str_replace(" ", "_", $reason), "ticks" => $this->fightTicks,
            ]);
        }
        if ($this->hasBot()) $this->bot->setHealth((float) $this->bot->getMaxHealth());
        $this->save();
        $this->refreshNameTag();
    }

    private function sendHud(Player $p): void {
        if ($this->mode === model::SUMO) {
            $p->sendTip(TF::WHITE . "Edge " . round($this->edgeDistance($p->getPosition()->x, $p->getPosition()->z), 1));
            return;
        }
        $botHp = $this->hasBot() ? round($this->bot->getHealth() / 2, 1) : 0;
        $p->sendTip(TF::WHITE . "You " . round($this->playerHealth / 2, 1) . " ❤   Bot " . $botHp . " ❤");
    }

    public function refreshNameTag(): void {
        if (!$this->hasBot()) return;
        $tag = TF::WHITE . $this->botName . "\n" . $this->levelName() . " · " . (self::MODE_NAMES[$this->mode] ?? "") . ($this->paused ? " · paused" : "");
        if ($this->debug) {
            $t = $this->model->telemetry();
            $tag .= "\n" . $this->model->currentTactic() . " · " . $t["hitsLanded"] . " hits";
        }
        $this->bot->setNameTag($tag);
    }

    public function setPaused(bool $paused): void {
        $this->paused = $paused;
        $this->refreshNameTag();
    }

    public function panic(string $why): void {
        $this->plugin->getLogger()->warning("Removing bot of {$this->owner}: $why");
        $this->player()?->sendMessage(PBM::PREFIX . "The bot ran into an error and was removed.");
        $this->state = self::STATE_IDLE;
        $this->despawnBot();
    }

    public function despawnBot(bool $now = false): void {
        $bot = $this->bot;
        $this->bot = null;
        $this->state = self::STATE_IDLE;
        if ($bot === null || $bot->isClosed()) return;
        try {
            $now ? $bot->close() : $bot->flagForDespawn();
        } catch (\Throwable $e) {
            $this->plugin->getLogger()->logException($e);
        }
    }

    public function destroy(bool $now = false): void {
        if ($this->state !== self::STATE_IDLE) $this->finish(null, "duel cancelled");
        $this->despawnBot($now);
        $this->recorder->flush(true);
        $this->save();
    }
}
