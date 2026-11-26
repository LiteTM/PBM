<?php

declare(strict_types=1);

namespace pbm\training;

use pbm\bot\PbmBot;
use pbm\duel\DuelSession;
use pbm\model;
use pbm\PBM;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\Lava;
use pocketmine\block\Water;
use pocketmine\item\Item;
use pocketmine\lang\Translatable;
use pocketmine\player\Player;
use pocketmine\utils\TextFormat as TF;

final class TrainingRecorder {
    private const MAX_BUFFER = 4000;

    private array $buffer = [];
    private ?array $prev = null;
    private bool $wasUsingItem = false;
    private bool $wasSprinting = false;
    private bool $wasSneaking = false;
    private int $chatThisSecond = 0;
    private int $chatSecond = 0;
    private int $dropped = 0;

    public function __construct(private PBM $plugin, private DuelSession $session) {}

    public function path(): string {
        return $this->plugin->getDataFolder() . "TR.txt";
    }

    private function line(string $type, array $fields): void {
        try {
            $tick = $this->plugin->getServer()->getTick();
            $time = date("Y-m-d H:i:s") . sprintf(".%03d", (int) (fmod(microtime(true), 1.0) * 1000));
            $parts = [];
            foreach ($fields as $k => $v) {
                if (is_bool($v)) $v = $v ? 1 : 0;
                elseif (is_float($v)) $v = round($v, 3);
                elseif (is_array($v)) $v = implode(",", array_map(fn($x) => is_float($x) ? round($x, 3) : (string) $x, $v));
                $parts[] = $k . "=" . str_replace(" ", "_", (string) $v);
            }
            if (count($this->buffer) >= self::MAX_BUFFER) {
                $this->dropped++;
                return;
            }
            $this->buffer[] = sprintf("%-9d %-23s %-16s %-16s %s", $tick, $time, $this->session->owner, $type, implode(" ", $parts));
        } catch (\Throwable $e) {
            $this->plugin->getLogger()->debug("[PBM+] recorder line failed: " . $e->getMessage());
        }
    }

    public function flush(bool $now = false): void {
        if ($this->buffer === [] && $this->dropped === 0) return;
        if ($this->dropped > 0) {
            $this->buffer[] = sprintf("%-9d %-23s %-16s %-16s dropped=%d", $this->plugin->getServer()->getTick(), date("Y-m-d H:i:s.000"), $this->session->owner, "buffer_overflow", $this->dropped);
            $this->dropped = 0;
        }
        $data = implode(PHP_EOL, $this->buffer) . PHP_EOL;
        $this->buffer = [];
        try {
            if ($now) {
                file_put_contents($this->path(), $data, FILE_APPEND | LOCK_EX);
            } else {
                $this->plugin->getServer()->getAsyncPool()->submitTaskToWorker(new AsyncAppendTask($this->path(), $data), 0);
            }
        } catch (\Throwable $e) {
            $this->plugin->getLogger()->warning("[PBM+] could not queue training data: " . $e->getMessage());
        }
    }

    public function chat(string $text): void {
        if (!$this->session->trainingChat || $text === "") return;
        $second = (int) (microtime(true));
        if ($second !== $this->chatSecond) {
            $this->chatSecond = $second;
            $this->chatThisSecond = 0;
        }
        if (++$this->chatThisSecond > 4) return;
        $this->session->player()?->sendMessage(TF::WHITE . "[TTR]: " . $text);
    }

    public function event(string $type, array $fields, string $human = ""): void {
        $this->line($type, $fields);
        if ($human !== "") $this->chat($human);
    }

    public function roundEvent(string $type, array $fields): void {
        $this->line($type, $fields);
        $this->chat(match ($type) {
            "round_start" => "Round started (" . ($fields["mode"] ?? "?") . "). Recording your movement and combat.",
            "round_end" => "Round ended: winner " . ($fields["winner"] ?? "?") . ", reason " . str_replace("_", " ", (string) ($fields["reason"] ?? "")) . ". Model saved.",
            default => $type,
        });
        if ($type === "round_end") $this->flush();
    }

    public function itemSwitch(Player $p, int $slot, Item $item): void {
        $this->event("item_switch", ["slot" => $slot, "item" => $item->getName()], "You switched to slot " . ($slot + 1) . " (" . $item->getName() . ")");
    }

    public function observeTick(Player $p, PbmBot $bot, int $tick, array $facts): void {
        try {
            $pos = $p->getPosition();
            $loc = $p->getLocation();
            $motion = $p->getMotion();
            $prev = $this->prev;
            $dx = $prev === null ? 0.0 : $pos->x - $prev["x"];
            $dy = $prev === null ? 0.0 : $pos->y - $prev["y"];
            $dz = $prev === null ? 0.0 : $pos->z - $prev["z"];
            $this->prev = ["x" => $pos->x, "y" => $pos->y, "z" => $pos->z, "onGround" => $p->isOnGround()];
            $look = $p->getDirectionVector();
            $speed = sqrt($dx * $dx + $dz * $dz);
            $jumping = $prev !== null && $prev["onGround"] && !$p->isOnGround() && $dy > 0.0;
            $falling = !$p->isOnGround() && $dy < 0.0;
            $world = $p->getWorld();
            $feet = $world->getBlockAt((int) floor($pos->x), (int) floor($pos->y), (int) floor($pos->z));
            $inputs = model::deriveInputs($dx, $dz, $loc->yaw);

            $botPos = $bot->getPosition();
            $bdx = $botPos->x - $pos->x;
            $bdy = $botPos->y - $pos->y;
            $bdz = $botPos->z - $pos->z;
            $hdist = sqrt($bdx * $bdx + $bdz * $bdz);
            $dist = sqrt($hdist * $hdist + $bdy * $bdy);
            $facing = $dist > 0.0001 ? ($look->x * $bdx + $look->y * $bdy + $look->z * $bdz) / $dist : 0.0;
            $angle = abs(model::wrapDegrees(model::yawTo($pos->x, $pos->z, $botPos->x, $botPos->z) - $loc->yaw));

            $fields = [
                "pos" => [$pos->x, $pos->y, $pos->z], "delta" => [$dx, $dy, $dz], "motion" => [$motion->x, $motion->y, $motion->z],
                "speed" => $speed * 20.0, "yaw" => $loc->yaw, "pitch" => $loc->pitch, "look" => [$look->x, $look->y, $look->z],
                "ground" => $p->isOnGround(), "sprint" => $p->isSprinting(), "sneak" => $p->isSneaking(), "jumping" => $jumping, "falling" => $falling,
                "fallDist" => $p->getFallDistance(), "swim" => $p->isSwimming(), "glide" => $p->isGliding(), "crawl" => "n/a",
                "water" => $feet instanceof Water, "lava" => $feet instanceof Lava, "cobweb" => $feet->getTypeId() === BlockTypeIds::COBWEB,
                "keys" => ($inputs["forward"] ? "W" : "") . ($inputs["left"] ? "A" : "") . ($inputs["backward"] ? "S" : "") . ($inputs["right"] ? "D" : "") . ($jumping ? "J" : "") . ($p->isSprinting() ? "R" : "") . ($p->isSneaking() ? "C" : ""),
                "using" => $p->isUsingItem(), "held" => $p->getInventory()->getItemInHand()->getName(), "slot" => $p->getInventory()->getHeldItemIndex(),
                "offhand" => $p->getOffHandInventory()->getItem(0)->getName(),
                "armor" => array_map(fn(Item $i) => $i->isNull() ? "-" : $i->getName(), array_values($p->getArmorInventory()->getContents(true))),
                "hp" => $p->getHealth(), "absorb" => $p->getAbsorption(), "food" => $p->getHungerManager()->getFood(), "effects" => $this->effects($p),
                "dist3d" => $dist, "hdist" => $hdist, "angle" => $angle, "facing" => $facing,
            ];
            $session = $this->session;
            if ($session->mode === model::SUMO) {
                $ring = $session->ringInfo();
                $edge = $session->edgeDistance($pos->x, $pos->z);
                $botEdge = $session->edgeDistance($botPos->x, $botPos->z);
                $fields["edge"] = $edge;
                $fields["inside"] = $edge >= 0.0;
                $fields["closerToEdge"] = abs($edge - $botEdge) < 0.1 ? "equal" : ($edge < $botEdge ? "player" : "bot");
                $fields["ring"] = [$ring["x"], $ring["z"], $ring["radius"]];
            }
            if (isset($facts["predictedNext"])) {
                $fields["predicted"] = $facts["predictedNext"];
                $fields["style"] = $facts["style"] ?? "?";
            }
            $this->line("move", $fields);

            $using = $p->isUsingItem();
            if ($using !== $this->wasUsingItem) $this->event($using ? "item_use_start" : "item_use_stop", ["item" => $p->getInventory()->getItemInHand()->getName()]);
            $this->wasUsingItem = $using;
            if ($p->isSprinting() !== $this->wasSprinting) $this->line($p->isSprinting() ? "sprint_start" : "sprint_stop", []);
            $this->wasSprinting = $p->isSprinting();
            if ($p->isSneaking() !== $this->wasSneaking) $this->line($p->isSneaking() ? "sneak_start" : "sneak_stop", []);
            $this->wasSneaking = $p->isSneaking();

            if ($tick % 20 === 0) $this->flush();
        } catch (\Throwable $e) {
            $this->plugin->getLogger()->debug("[PBM+] observe failed: " . $e->getMessage());
        }
    }

    private function effects(Player $p): array {
        $out = [];
        foreach ($p->getEffects()->all() as $e) {
            $name = $e->getType()->getName();
            $out[] = ($name instanceof Translatable ? $name->getText() : (string) $name) . ":" . ($e->getAmplifier() + 1) . ":" . $e->getDuration();
        }
        return $out === [] ? ["none"] : $out;
    }
}
