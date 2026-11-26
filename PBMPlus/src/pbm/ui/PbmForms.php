<?php

declare(strict_types=1);

namespace pbm\ui;

use dktapps\pmforms\CustomForm;
use dktapps\pmforms\CustomFormResponse;
use dktapps\pmforms\element\Dropdown;
use dktapps\pmforms\element\Input;
use dktapps\pmforms\element\Label;
use dktapps\pmforms\element\Slider;
use dktapps\pmforms\element\Toggle;
use dktapps\pmforms\MenuForm;
use dktapps\pmforms\MenuOption;
use dktapps\pmforms\ModalForm;
use pbm\duel\DuelSession;
use pbm\model;
use pbm\PBM;
use pocketmine\player\Player;
use pocketmine\utils\TextFormat as TF;

final class PbmForms {
    private const LEVELS = [model::EASY, model::MEDIUM, model::HARD];

    public function __construct(private PBM $plugin) {}

    private function guard(Player $p, \Closure $fn): void {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->plugin->getLogger()->logException($e);
            $p->sendMessage(PBM::PREFIX . "Something went wrong: " . $e->getMessage());
        }
    }

    private function menu(Player $p, string $title, string $text, array $buttons): void {
        $p->sendForm(new MenuForm($title, $text, array_map(fn(array $b) => new MenuOption(TF::BOLD . $b[0]), $buttons),
            function(Player $p, int $i) use ($buttons): void {
                if (isset($buttons[$i])) $this->guard($p, fn() => ($buttons[$i][1])($p));
            }));
    }

    public function main(Player $p): void {
        $s = $this->plugin->session($p);
        $kb = $s->knockback();
        $text = $s->botName . " · " . $s->levelName() . " · " . DuelSession::MODE_NAMES[$s->mode] . "\n"
            . "Reach " . round($s->reach, 1) . " · " . $kb["name"] . " knockback · " . $s->statusText();
        $buttons = [
            ["Start duel", fn(Player $p) => $this->modePicker($p)],
            ["Settings", fn(Player $p) => $this->settings($p)],
        ];
        if ($s->hasBot()) {
            $buttons[] = [$s->paused ? "Resume bot" : "Pause bot", fn(Player $p) => $this->plugin->togglePause($p)];
            $buttons[] = [TF::RED . "Delete bot", fn(Player $p) => $this->plugin->deleteBot($p)];
        }
        $buttons[] = ["Training report", fn(Player $p) => $this->report($p)];
        $buttons[] = ["Debug report", fn(Player $p) => $this->debug($p)];
        $this->menu($p, "PBM+ (Beta)", $text, $buttons);
    }

    private function modePicker(Player $p): void {
        $buttons = [];
        foreach (DuelSession::MODE_NAMES as $mode => $name) {
            $buttons[] = [$name, fn(Player $p) => $this->plugin->session($p)->startDuel($p, $mode)];
        }
        $buttons[] = ["Back", fn(Player $p) => $this->main($p)];
        $this->menu($p, "Start duel", "Pick a mode.", $buttons);
    }

    public function settings(Player $p): void {
        $s = $this->plugin->session($p);
        $modes = array_keys(DuelSession::MODE_NAMES);
        $presets = array_keys(DuelSession::KB_PRESETS);
        $elements = [
            new Input("name", "Name", "Bot", $s->botName),
            new Dropdown("mode", "Mode", array_values(DuelSession::MODE_NAMES), (int) array_search($s->mode, $modes, true)),
            $s->training
                ? new Label("level", "Level: off while Training mode is on")
                : new Dropdown("level", "Level", ["Easy", "Medium", "Hard"], (int) array_search($s->level, self::LEVELS, true)),
            new Slider("reach", "Reach (blocks)", model::MIN_REACH, model::MAX_REACH, 0.1, model::clamp($s->reach, model::MIN_REACH, model::MAX_REACH)),
            new Dropdown("kbPreset", "Knockback", array_map(fn(array $k) => $k["name"], array_values(DuelSession::KB_PRESETS)), (int) array_search($s->kbPreset, $presets, true)),
            new Slider("kbHorizontal", "Custom knockback: horizontal", 0.0, 1.5, 0.01, model::clamp($s->kbHorizontal, 0.0, 1.5)),
            new Slider("kbVertical", "Custom knockback: vertical", 0.0, 1.5, 0.01, model::clamp($s->kbVertical, 0.0, 1.5)),
            new Slider("kbCooldown", "Custom hit delay (ticks)", 0, 20, 1, (float) $s->kbCooldown),
            new Slider("ring", "Sumo ring radius", 3, 10, 0.5, model::clamp($s->ringRadius, 3.0, 10.0)),
            new Toggle("countdown", "Countdown", $s->countdown),
            new Toggle("training", "Training mode", $s->training),
            new Toggle("trainingChat", "Training messages", $s->trainingChat),
            new Toggle("debug", "Debug info", $s->debug),
        ];
        $p->sendForm(new CustomForm("Settings (Beta)", $elements, function(Player $p, CustomFormResponse $r) use ($s, $modes, $presets): void {
            $this->guard($p, function() use ($p, $r, $s, $modes, $presets): void {
                $all = $r->getAll();
                $s->botName = DuelSession::cleanName((string) ($all["name"] ?? $s->botName));
                $s->mode = $modes[(int) ($all["mode"] ?? 0)] ?? model::SUMO;
                if (is_int($all["level"] ?? null)) $s->level = self::LEVELS[$all["level"]] ?? model::MEDIUM;
                $s->reach = model::clamp((float) ($all["reach"] ?? model::REACH), model::MIN_REACH, model::MAX_REACH);
                $s->kbPreset = $presets[(int) ($all["kbPreset"] ?? 0)] ?? "hive";
                $s->kbHorizontal = model::clamp((float) ($all["kbHorizontal"] ?? 0.4), 0.0, 1.5);
                $s->kbVertical = model::clamp((float) ($all["kbVertical"] ?? 0.4), 0.0, 1.5);
                $s->kbCooldown = (int) model::clamp((float) ($all["kbCooldown"] ?? 10), 0, 20);
                $s->ringRadius = model::clamp((float) ($all["ring"] ?? 5.0), 3.0, 10.0);
                $s->countdown = (bool) ($all["countdown"] ?? true);
                $s->training = (bool) ($all["training"] ?? false);
                $s->trainingChat = (bool) ($all["trainingChat"] ?? true);
                $s->debug = (bool) ($all["debug"] ?? false);
                $s->applySettings();
                $s->save();
                $p->sendMessage(PBM::PREFIX . "Settings saved.");
            });
        }));
    }

    private function report(Player $p): void {
        $m = $this->plugin->session($p)->model;
        $l = $m->exportLearned();
        $lines = [
            "Duels: " . $l["duels"] . " (bot won " . $l["wins"] . ", lost " . $l["losses"] . ")",
            "Your style: " . $m->styleLabel(),
            "Distance: " . round($l["preferredDistance"], 1) . " · hit range " . round($l["hitDistance"], 1),
            "CPS: " . round($l["cps"], 1) . " · strafing " . round($l["strafeRate"] * 100) . "% · jumping " . round($l["jumpRate"] * 100) . "%",
            "W-tap " . round($l["wtapRate"] * 100) . "% · jump reset " . round($l["jumpResetRate"] * 100) . "%",
            "Reaction " . round($l["reactionTicks"], 1) . " ticks · aggression " . round($l["aggression"] * 100) . "%",
        ];
        $best = array_slice($m->banditTable(), 0, 3, true);
        if ($best !== []) $lines[] = "Works best against you: " . implode(", ", array_keys($best));
        $this->menu($p, "Training report", implode("\n", $lines), [
            ["Reset learned model", fn(Player $p) => $this->confirmReset($p)],
            ["Back", fn(Player $p) => $this->main($p)],
        ]);
    }

    public function debug(Player $p): void {
        $s = $this->plugin->session($p);
        $m = $s->model;
        $t = $m->telemetry();
        $rejected = [];
        foreach ($t["rejected"] as $why => $n) $rejected[] = "$why $n";
        $lines = [
            "Status: " . $s->statusText() . " · " . model::LEVEL_NAMES[$m->activeLevel()] . " · reach " . round($m->reach(), 1),
            "Hits " . $t["hitsLanded"] . " from " . $t["clicks"] . " clicks · aim misses " . $t["aimMisses"],
            "Rejected: " . ($rejected === [] ? "none" : implode(", ", $rejected)),
            "In reach " . $t["inReachPct"] . "% · distance " . $t["avgDistance"] . " · strafe " . $t["avgStrafe"],
            "Jumps " . $t["jumps"] . " · autojumps " . $t["autojumps"] . " · edge saves " . $t["edgeSaves"],
            "Errors: " . ($m->errors() === 0 ? "none" : $m->errors() . " (" . $m->lastError() . ")"),
        ];
        $this->menu($p, "Debug report", implode("\n", $lines), [
            ["Refresh", fn(Player $p) => $this->debug($p)],
            ["Back", fn(Player $p) => $this->main($p)],
        ]);
    }

    private function confirmReset(Player $p): void {
        $p->sendForm(new ModalForm("Reset learned model", "Forget everything the bot learned from you?", function(Player $p, bool $yes): void {
            if (!$yes) return;
            $this->guard($p, function() use ($p): void {
                $s = $this->plugin->session($p);
                $s->model->forget();
                $s->save();
                $p->sendMessage(PBM::PREFIX . "Learned model reset.");
            });
        }, "Reset", "Cancel"));
    }
}
