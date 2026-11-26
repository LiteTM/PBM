<?php

declare(strict_types=1);

namespace pbm;

use pbm\bot\PbmBot;
use pbm\duel\DuelSession;
use pbm\ui\PbmForms;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerItemHeldEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use pocketmine\utils\TextFormat as TF;

final class PBM extends PluginBase implements Listener {
    public const PREFIX = TF::AQUA . TF::BOLD . "[PBM+]" . TF::RESET . TF::WHITE . " ";
    private const FLUSH_TICKS = 40;
    private const STARTUP_TEST_TICKS = 200;

    private array $sessions = [];
    private PbmForms $forms;

    private const BANNER = [
        ' ____  ____  __  __      ',
        '|  _ \| __ )|  \/  |  _   ',
        '| |_) |  _ \| |\/| |_| |_ ',
        '|  __/| |_) | |  | |_   _|',
        '|_|   |____/|_|  |_| |_|  ',
    ];
    private const BAR_WIDTH = 24;
    private const SPINNER = ["|", "/", "-", "\\"];

    protected function onEnable(): void {
        $log = $this->getLogger();
        $started = microtime(true);
        foreach (self::BANNER as $line) $log->info(TF::AQUA . $line);
        $log->info(TF::WHITE . "PocketMine Behaviour Model (BETA) v" . $this->getDescription()->getVersion() . "  ·  made by @Phrqndy");

        $steps = [
            ["Migrating old data", false, function(): string {
                $this->migrateOldData();
                return "done";
            }],
            ["Building menus", true, function(): string {
                $this->forms = new PbmForms($this);
                return "ready";
            }],
            ["Registering events", true, function(): string {
                $this->getServer()->getPluginManager()->registerEvents($this, $this);
                return "damage, quit, item switch";
            }],
            ["Starting training writer", true, function(): string {
                $this->getScheduler()->scheduleRepeatingTask(new ClosureTask(function(): void {
                    foreach ($this->sessions as $session) {
                        try {
                            $session->recorder->flush();
                        } catch (\Throwable $e) {
                            $this->getLogger()->logException($e);
                        }
                    }
                }), self::FLUSH_TICKS);
                return "every " . (self::FLUSH_TICKS / 20) . "s";
            }],
            ["Testing behaviour model", false, function(): string {
                $problems = model::selfTest(self::STARTUP_TEST_TICKS);
                if ($problems !== []) throw new \RuntimeException(count($problems) . " problem(s): " . implode("; ", array_slice($problems, 0, 2)));
                return count(model::MODES) * 12 . " fights simulated";
            }],
        ];

        $total = count($steps);
        foreach ($steps as $i => [$label, $essential, $run]) {
            $t = microtime(true);
            try {
                $detail = $run();
                $status = "OK";
            } catch (\Throwable $e) {
                $detail = $e->getMessage();
                $status = "FAIL";
                $log->logException($e);
                if ($essential) {
                    $log->critical("PBM+ could not start: " . $label . " failed. Disabling.");
                    $this->getServer()->getPluginManager()->disablePlugin($this);
                    return;
                }
            }
            $log->info(self::progressLine($i + 1, $total, $label, $status, $detail, (microtime(true) - $t) * 1000));
        }
        $log->info(self::PREFIX . "Ready in " . round((microtime(true) - $started) * 1000) . " ms  ·  made by @Phrqndy");
    }

    private static function progressLine(int $done, int $total, string $label, string $status, string $detail, float $ms): string {
        $filled = (int) round($done / $total * self::BAR_WIDTH);
        $bar = $done === $total ? str_repeat("=", self::BAR_WIDTH) : str_repeat("=", max(0, $filled - 1)) . ">" . str_repeat(" ", self::BAR_WIDTH - $filled);
        $spin = $done === $total ? "*" : self::SPINNER[$done % count(self::SPINNER)];
        return sprintf("%s%s [%s] %3d%%  %-26s %s (%s, %d ms)", TF::WHITE, $spin, $bar, (int) round($done / $total * 100), $label, $status, $detail, (int) round($ms));
    }

    protected function onDisable(): void {
        foreach ($this->sessions as $session) {
            try {
                $session->destroy(true);
            } catch (\Throwable $e) {
                $this->getLogger()->logException($e);
            }
        }
        $this->sessions = [];
    }

    private function migrateOldData(): void {
        try {
            $old = $this->getServer()->getDataPath() . "plugin_data" . DIRECTORY_SEPARATOR . "BotDuels" . DIRECTORY_SEPARATOR . "players";
            $new = $this->getDataFolder() . "players";
            if (!is_dir($old) || is_dir($new)) return;
            mkdir($new, 0777, true);
            $copied = 0;
            foreach (scandir($old) ?: [] as $file) {
                if (!str_ends_with($file, ".json")) continue;
                if (copy($old . DIRECTORY_SEPARATOR . $file, $new . DIRECTORY_SEPARATOR . $file)) $copied++;
            }
            $this->getLogger()->info("Copied learned data of $copied player(s) from the old BotDuels plugin.");
        } catch (\Throwable $e) {
            $this->getLogger()->warning("Could not copy old BotDuels data: " . $e->getMessage());
        }
    }

    public function session(Player $p): DuelSession {
        return $this->sessions[strtolower($p->getName())] ??= new DuelSession($this, $p->getName());
    }

    public function existingSession(Player $p): ?DuelSession {
        return $this->sessions[strtolower($p->getName())] ?? null;
    }

    public function deleteBot(Player $p): void {
        $s = $this->existingSession($p);
        if ($s === null || !$s->hasBot()) {
            $p->sendMessage(self::PREFIX . "You have no bot.");
            return;
        }
        $s->destroy();
        $p->sendMessage(self::PREFIX . "Bot deleted.");
    }

    public function togglePause(Player $p): void {
        $s = $this->session($p);
        $s->setPaused(!$s->paused);
        $p->sendMessage(self::PREFIX . "Bot " . ($s->paused ? "paused" : "resumed") . ".");
    }

    public function onCommand(CommandSender $sender, Command $command, string $label, array $args): bool {
        try {
            if (!$sender instanceof Player) {
                $sender->sendMessage("Use this in-game.");
                return true;
            }
            switch (strtolower($args[0] ?? "")) {
                case "":
                    $this->forms->main($sender);
                    return true;
                case "duel":
                    $this->session($sender)->startDuel($sender, $args[1] ?? $this->session($sender)->mode);
                    return true;
                case "delete":
                    $this->deleteBot($sender);
                    return true;
                case "pause":
                    $this->togglePause($sender);
                    return true;
                case "debug":
                    $this->forms->debug($sender);
                    return true;
                default:
                    $sender->sendMessage(self::PREFIX . "PBM+ beta. Commands: /pbm, /pbm duel [sumo|classic|midfight], /pbm pause, /pbm delete, /pbm debug");
                    return true;
            }
        } catch (\Throwable $e) {
            $this->getLogger()->logException($e);
            $sender->sendMessage(self::PREFIX . "Something went wrong: " . $e->getMessage());
            return true;
        }
    }

    /**
     * @priority HIGH
     */
    public function onDamage(EntityDamageEvent $event): void {
        $bot = $event->getEntity();
        if (!$bot instanceof PbmBot) return;
        try {
            if ($event->getCause() === EntityDamageEvent::CAUSE_VOID) {
                $event->cancel();
                $bot->session->finish(true, "the bot fell into the void");
                $bot->session->despawnBot();
                return;
            }
            $damager = $event instanceof EntityDamageByEntityEvent ? $event->getDamager() : null;
            if (!$damager instanceof Player || strtolower($damager->getName()) !== strtolower($bot->session->owner)) {
                $event->cancel();
                return;
            }
            $bot->session->onPlayerHitBot($event, $bot, $damager);
        } catch (\Throwable $e) {
            $event->cancel();
            $this->getLogger()->logException($e);
        }
    }

    public function onItemHeld(PlayerItemHeldEvent $event): void {
        try {
            $s = $this->existingSession($event->getPlayer());
            if ($s !== null && $s->training && $s->isFighting()) $s->recorder->itemSwitch($event->getPlayer(), $event->getSlot(), $event->getItem());
        } catch (\Throwable $e) {
            $this->getLogger()->logException($e);
        }
    }

    public function onQuit(PlayerQuitEvent $event): void {
        $key = strtolower($event->getPlayer()->getName());
        $s = $this->sessions[$key] ?? null;
        unset($this->sessions[$key]);
        if ($s === null) return;
        try {
            $s->destroy();
        } catch (\Throwable $e) {
            $this->getLogger()->logException($e);
        }
    }
}
