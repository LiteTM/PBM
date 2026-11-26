<?php

declare(strict_types=1);

namespace pbm;

final class model {
    public const EASY = 0;
    public const MEDIUM = 1;
    public const HARD = 2;
    public const TRAINED = 3;

    public const SUMO = "sumo";
    public const CLASSIC = "classic";
    public const MIDFIGHT = "midfight";
    public const MODES = [self::SUMO, self::CLASSIC, self::MIDFIGHT];

    public const LEVEL_NAMES = [self::EASY => "Easy", self::MEDIUM => "Medium", self::HARD => "Hard", self::TRAINED => "Trained"];

    public const REACH = 3.0;
    public const MIN_REACH = 1.5;
    public const MAX_REACH = 6.0;

    public const WALK_SPEED = 0.2158;
    public const SPRINT_SPEED = 0.2806;

    public const HITBOX_HALF = 0.3;
    public const EYE_HEIGHT = 1.62;

    public const PATH_CLEAR = 0;
    public const PATH_STEP = 1;
    public const PATH_WALL = 2;
    public const PATH_DROP = 3;

    public const TACTICS = [
        "idle", "approach", "sprint_in", "pressure", "engage", "strafe_left", "strafe_right", "circle", "w_tap",
        "ad_spam", "jump_reset", "crit_jump", "edge_recover", "edge_push",
        "dodge", "combo_lock", "combo_escape", "reach_poke", "feint", "sprint_reset",
        "trade", "zigzag", "chase", "counter_strafe", "jump_strafe", "stutter_step", "angle_cut",
        "punish_whiff", "side_step_edge", "wall_slide", "strafe_fight", "jump_in",
    ];

    public const PROFILES = [
        self::EASY => [
            "reaction" => [8, 14], "trackDelay" => 3, "turnSpeed" => 10.0, "turnAccel" => 2.6, "aimNoise" => 4.5, "overshoot" => 0.3,
            "cps" => [6.5, 1.5], "pattern" => "legit", "reachUse" => 0.55, "aggression" => 0.8, "strafeSkill" => 0.25, "wtapSkill" => 0.08,
            "jumpReset" => 0.06, "critSkill" => 0.05, "edgeSense" => 0.4, "comboSkill" => 0.25, "comboEscape" => 0.2, "hurtSync" => 0.0,
            "mistakes" => 0.12, "predict" => 1.0,
        ],
        self::MEDIUM => [
            "reaction" => [5, 9], "trackDelay" => 2, "turnSpeed" => 16.0, "turnAccel" => 4.0, "aimNoise" => 2.4, "overshoot" => 0.18,
            "cps" => [9.5, 1.7], "pattern" => "jitter", "reachUse" => 0.75, "aggression" => 0.9, "strafeSkill" => 0.5, "wtapSkill" => 0.4,
            "jumpReset" => 0.35, "critSkill" => 0.2, "edgeSense" => 0.7, "comboSkill" => 0.55, "comboEscape" => 0.5, "hurtSync" => 0.35,
            "mistakes" => 0.05, "predict" => 2.0,
        ],
        self::HARD => [
            "reaction" => [2, 5], "trackDelay" => 1, "turnSpeed" => 26.0, "turnAccel" => 6.5, "aimNoise" => 1.1, "overshoot" => 0.08,
            "cps" => [12.5, 1.5], "pattern" => "butterfly", "reachUse" => 0.95, "aggression" => 1.0, "strafeSkill" => 0.8, "wtapSkill" => 0.8,
            "jumpReset" => 0.75, "critSkill" => 0.35, "edgeSense" => 0.95, "comboSkill" => 0.9, "comboEscape" => 0.85, "hurtSync" => 0.8,
            "mistakes" => 0.015, "predict" => 3.0,
        ],
    ];

    private const SURVIVAL = ["edge_recover", "side_step_edge", "wall_slide"];

    private const MIN_COMMIT = 4;
    private const MAX_COMMIT = 28;
    private const MEMORY = 48;
    private const HURT_TIME = 10;

    private string $mode;
    private int $level;
    private bool $training = false;
    private array $profile;
    private array $learned;
    private array $traits;

    private array $memory = [];
    private int $tick = 0;

    private string $tactic = "idle";
    private int $tacticUntil = 0;
    private int $tacticStarted = 0;
    private string $reason = "starting up";
    private array $tacticHistory = [];

    private float $forward = 0.0;
    private float $strafe = 0.0;
    private int $strafeDir = 1;
    private int $strafeSwitchAt = 0;

    private float $yawVel = 0.0;
    private float $pitchVel = 0.0;
    private ?float $overshootYaw = null;
    private float $noisePhase = 0.0;

    private int $nextClickTick = 0;
    private int $burstLeft = 0;
    private int $clicksThisSecond = 0;
    private int $clickSecond = 0;

    private int $lastHitTick = -1000;
    private int $lastHurtTick = -1000;
    private int $myCombo = 0;
    private int $theirCombo = 0;
    private int $jumpQueuedAt = -1;
    private int $wtapUntil = -1;
    private int $staggerUntil = -1;
    private int $targetHurtUntil = -1;

    private float $fatigue = 0.0;
    private float $reach = self::REACH;
    private int $mistakeUntil = -1;
    private float $mistakeYaw = 0.0;

    private float $confidence = 0.5;
    private float $tilt = 0.0;

    private int $roundStartTick = 0;
    private int $stuckTicks = 0;
    private array $lastPos = [0.0, 0.0];
    private int $unstickDir = 1;
    private int $unstickUntil = -1;

    private int $seed;

    private int $errors = 0;
    private string $lastError = "";
    private array $telemetry = [];

    private array $lastTargetSnap = [];
    private int $lastSide = 0;
    private int $sideSince = 0;

    public function __construct(string $mode = self::SUMO, int $level = self::MEDIUM, array $learned = [], ?int $seed = null) {
        $this->mode = self::validMode($mode);
        $this->level = isset(self::PROFILES[$level]) ? $level : self::MEDIUM;
        $this->profile = self::PROFILES[$this->level];
        $this->learned = self::defaultLearned();
        $this->seed = $seed ?? random_int(1, 2147483646);
        $this->traits = $this->rollTraits();
        $this->importLearned($learned);
        $this->resetTelemetry();
    }

    public static function validMode(string $mode): string {
        $mode = strtolower(trim($mode));
        return in_array($mode, self::MODES, true) ? $mode : self::SUMO;
    }

    public function setMode(string $mode): void {
        $this->mode = self::validMode($mode);
    }

    public function setReach(float $reach): void {
        $this->reach = self::clamp($reach, self::MIN_REACH, self::MAX_REACH);
    }

    public function reach(): float {
        return $this->reach;
    }

    public function setLevel(int $level): void {
        if (!isset(self::PROFILES[$level])) return;
        $this->level = $level;
        if (!$this->training) $this->profile = self::PROFILES[$level];
    }

    public function activeLevel(): int {
        return $this->training ? self::TRAINED : $this->level;
    }

    public function setTraining(bool $on): void {
        $this->training = $on;
        $this->profile = $on ? $this->trainedProfile() : self::PROFILES[$this->level];
    }

    public function reset(): void {
        $this->memory = [];
        $this->tactic = "idle";
        $this->tacticUntil = 0;
        $this->forward = 0.0;
        $this->strafe = 0.0;
        $this->yawVel = 0.0;
        $this->pitchVel = 0.0;
        $this->overshootYaw = null;
        $this->myCombo = 0;
        $this->theirCombo = 0;
        $this->lastHitTick = -1000;
        $this->lastHurtTick = -1000;
        $this->targetHurtUntil = -1;
        $this->fatigue = 0.0;
        $this->burstLeft = 0;
        $this->tacticHistory = [];
        $this->stuckTicks = 0;
        $this->confidence = 0.5;
        $this->tilt = 0.0;
    }

    private function rollTraits(): array {
        return [
            "favouriteSide" => $this->rand() < 0.5 ? -1 : 1,
            "jumpiness" => $this->between(0.0, 1.0),
            "edgeComfort" => $this->between(1.2, 2.4),
            "clickRhythm" => $this->between(0.85, 1.15),
            "headBob" => $this->between(0.1, 0.35),
        ];
    }

    public static function defaultLearned(): array {
        return [
            "preferredDistance" => 2.6,
            "approachSpeed" => 0.24,
            "strafeRate" => 0.35,
            "strafeSwitchTicks" => 14.0,
            "jumpRate" => 0.06,
            "sprintRatio" => 0.7,
            "cps" => 8.5,
            "cpsSpread" => 1.8,
            "wtapRate" => 0.25,
            "comboLength" => 2.5,
            "aggression" => 0.55,
            "edgeCaution" => 0.6,
            "reactionTicks" => 6.0,
            "critRate" => 0.12,
            "turnSpeed" => 14.0,
            "aimError" => 3.0,
            "jumpResetRate" => 0.25,
            "sneakRate" => 0.03,
            "ringPushRate" => 0.3,
            "hitDistance" => 2.6,
            "samples" => 0,
            "duels" => 0,
            "wins" => 0,
            "losses" => 0,
        ];
    }

    private const LEARN_LIMITS = [
        "preferredDistance" => [1.2, 6.0], "approachSpeed" => [0.05, 0.4], "strafeRate" => [0.0, 1.0], "strafeSwitchTicks" => [3.0, 60.0],
        "jumpRate" => [0.0, 0.6], "sprintRatio" => [0.0, 1.0], "cps" => [2.0, 20.0], "cpsSpread" => [0.3, 5.0], "wtapRate" => [0.0, 1.0],
        "comboLength" => [0.0, 20.0], "aggression" => [0.0, 1.0], "edgeCaution" => [0.0, 1.0], "reactionTicks" => [1.0, 20.0],
        "critRate" => [0.0, 1.0], "turnSpeed" => [4.0, 40.0], "aimError" => [0.3, 15.0],
        "jumpResetRate" => [0.0, 1.0], "sneakRate" => [0.0, 1.0], "ringPushRate" => [0.0, 1.0], "hitDistance" => [0.5, 3.0],
    ];

    public function importLearned(array $data): void {
        foreach (self::defaultLearned() as $key => $default) {
            if (!array_key_exists($key, $data)) continue;
            $value = $data[$key];
            if (!is_int($value) && !is_float($value)) continue;
            if (!is_finite((float) $value)) continue;
            $this->learned[$key] = is_int($default) ? (int) $value : (float) $value;
        }
        $this->clampLearned();
        if ($this->training) $this->profile = $this->trainedProfile();
    }

    public function exportLearned(): array {
        return $this->learned;
    }

    private function clampLearned(): void {
        foreach (self::LEARN_LIMITS as $key => [$min, $max]) {
            $this->learned[$key] = self::clamp($this->learned[$key], $min, $max);
        }
        foreach (["samples", "duels", "wins", "losses"] as $key) $this->learned[$key] = max(0, (int) $this->learned[$key]);
    }

    private function trainedProfile(): array {
        $l = $this->learned;
        $r = (int) round($l["reactionTicks"]);
        return [
            "reaction" => [max(1, $r - 2), $r + 2],
            "trackDelay" => (int) self::clamp(round($l["reactionTicks"] / 4.0), 1.0, 3.0),
            "turnSpeed" => $l["turnSpeed"],
            "turnAccel" => max(1.5, $l["turnSpeed"] / 4.0),
            "aimNoise" => $l["aimError"] * 0.5,
            "overshoot" => self::clamp($l["aimError"] / 20.0, 0.05, 0.4),
            "cps" => [$l["cps"], $l["cpsSpread"]],
            "pattern" => $l["cps"] >= 12.0 ? "butterfly" : ($l["cps"] >= 8.0 ? "jitter" : "legit"),
            "reachUse" => self::clamp($l["hitDistance"] / $this->reach, 0.4, 1.0),
            "aggression" => max(0.75, $l["aggression"]),
            "strafeSkill" => $l["strafeRate"],
            "wtapSkill" => $l["wtapRate"],
            "jumpReset" => $l["jumpResetRate"],
            "critSkill" => $l["critRate"],
            "edgeSense" => $l["edgeCaution"],
            "comboSkill" => self::clamp($l["comboLength"] / 6.0, 0.1, 0.95),
            "comboEscape" => self::clamp(0.3 + $l["jumpResetRate"] * 0.5 + $l["strafeRate"] * 0.2, 0.1, 0.95),
            "hurtSync" => self::clamp(1.0 - $l["cps"] / 16.0, 0.0, 0.8),
            "mistakes" => 0.03,
            "predict" => self::clamp(4.0 - $l["reactionTicks"] / 4.0, 0.5, 3.5),
        ];
    }

    public static function clamp(float|int $v, float $min, float $max): float {
        if (is_float($v) && !is_finite($v)) return $min;
        return max($min, min($max, (float) $v));
    }

    public static function wrapDegrees(float $deg): float {
        if (!is_finite($deg)) return 0.0;
        $deg = fmod($deg, 360.0);
        if ($deg >= 180.0) $deg -= 360.0;
        if ($deg < -180.0) $deg += 360.0;
        return $deg;
    }

    public static function yawTo(float $x1, float $z1, float $x2, float $z2): float {
        $dx = $x2 - $x1;
        $dz = $z2 - $z1;
        if (abs($dx) < 1.0e-9 && abs($dz) < 1.0e-9) return 0.0;
        return self::wrapDegrees(rad2deg(atan2(-$dx, $dz)));
    }

    public static function pitchTo(float $x1, float $y1, float $z1, float $x2, float $y2, float $z2): float {
        $h = sqrt(($x2 - $x1) ** 2 + ($z2 - $z1) ** 2);
        $dy = $y2 - $y1;
        if ($h < 1.0e-9 && abs($dy) < 1.0e-9) return 0.0;
        return self::clamp(-rad2deg(atan2($dy, $h)), -89.9, 89.9);
    }

    public static function lookVector(float $yaw, float $pitch): array {
        $y = deg2rad($yaw);
        $p = deg2rad($pitch);
        return [-sin($y) * cos($p), -sin($p), cos($y) * cos($p)];
    }

    public static function horizontal(float $dx, float $dz): float {
        return sqrt($dx * $dx + $dz * $dz);
    }

    public static function inputToWorld(float $yaw, float $forward, float $strafe): array {
        $r = deg2rad($yaw);
        return [-sin($r) * $forward - cos($r) * $strafe, cos($r) * $forward - sin($r) * $strafe];
    }

    public static function worldToInput(float $yaw, float $dx, float $dz): array {
        $r = deg2rad($yaw);
        $f = -sin($r) * $dx + cos($r) * $dz;
        $s = -cos($r) * $dx - sin($r) * $dz;
        return [$f, $s];
    }

    private static function approach(float $current, float $target, float $step): float {
        if ($current < $target) return min($target, $current + $step);
        return max($target, $current - $step);
    }

    private static function sign(float $v): int {
        return $v > 0 ? 1 : ($v < 0 ? -1 : 0);
    }

    private function rand(): float {
        $x = $this->seed;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= ($x >> 17);
        $x ^= ($x << 5) & 0xFFFFFFFF;
        $x &= 0x7FFFFFFF;
        if ($x === 0) $x = 0x2545F491;
        $this->seed = $x;
        return $x / 2147483647.0;
    }

    private function chance(float $p): bool {
        return $this->rand() < self::clamp($p, 0.0, 1.0);
    }

    private function between(float $min, float $max): float {
        return $min + ($max - $min) * $this->rand();
    }

    private function gaussian(float $mean, float $sd): float {
        $u = max(1.0e-9, $this->rand());
        $v = $this->rand();
        return $mean + $sd * sqrt(-2.0 * log($u)) * cos(2.0 * M_PI * $v);
    }

    private static function smoothNoise(float $t): float {
        return sin($t * 1.7) * 0.5 + sin($t * 3.1 + 1.3) * 0.3 + sin($t * 7.3 + 2.1) * 0.2;
    }

    private function remember(array $target): void {
        $this->memory[] = $target;
        if (count($this->memory) > self::MEMORY) array_shift($this->memory);
    }

    private function snapshotAgo(int $ticks): array {
        $n = count($this->memory);
        if ($n === 0) return [];
        return $this->memory[max(0, $n - 1 - max(0, $ticks))];
    }

    private function decisionView(): array {
        [$min, $max] = $this->profile["reaction"];
        $delay = (int) round($this->between((float) $min, (float) $max) + $this->fatigue * 2.0);
        return $this->snapshotAgo($delay);
    }

    private function trackingView(): array {
        return $this->snapshotAgo((int) $this->profile["trackDelay"]);
    }

    private function velocity(int $window = 4): array {
        $n = count($this->memory);
        if ($n < 2) return [0.0, 0.0, 0.0];
        $window = max(1, min($window, $n - 1));
        $a = $this->memory[$n - 1 - $window];
        $b = $this->memory[$n - 1];
        return [($b["x"] - $a["x"]) / $window, ($b["y"] - $a["y"]) / $window, ($b["z"] - $a["z"]) / $window];
    }

    private function acceleration(): array {
        $n = count($this->memory);
        if ($n < 7) return [0.0, 0.0];
        [$vx1, , $vz1] = $this->velocity(3);
        $a = $this->memory[$n - 4];
        $b = $this->memory[$n - 7];
        $vx0 = ($a["x"] - $b["x"]) / 3.0;
        $vz0 = ($a["z"] - $b["z"]) / 3.0;
        return [($vx1 - $vx0) / 3.0, ($vz1 - $vz0) / 3.0];
    }

    private function predict(array $t, float $ticks): array {
        [$vx, $vy, $vz] = $this->velocity();
        [$ax, $az] = $this->acceleration();
        $ticks = self::clamp($ticks, 0.0, 6.0);
        $dx = self::clamp($vx * $ticks + 0.5 * $ax * $ticks * $ticks, -2.0, 2.0);
        $dz = self::clamp($vz * $ticks + 0.5 * $az * $ticks * $ticks, -2.0, 2.0);
        return ["x" => $t["x"] + $dx, "y" => $t["y"] + self::clamp($vy * $ticks, -0.6, 0.6), "z" => $t["z"] + $dz];
    }

    private function targetSideMotion(array $self): int {
        $n = count($this->memory);
        if ($n === 0) return 0;
        $last = $this->memory[$n - 1];
        [$vx, , $vz] = $this->velocity(5);
        $yaw = deg2rad(self::yawTo($self["x"], $self["z"], $last["x"], $last["z"]));
        $side = $vx * -cos($yaw) + $vz * -sin($yaw);
        if (abs($side) < 0.03) return 0;
        return $side > 0 ? 1 : -1;
    }

    private function analyse(array $self, array $decide, array $track, array $world): array {
        $dx = $decide["x"] - $self["x"];
        $dy = $decide["y"] - $self["y"];
        $dz = $decide["z"] - $self["z"];
        $hdist = self::horizontal($dx, $dz);
        $dist = sqrt($hdist * $hdist + $dy * $dy);

        $tdx = $track["x"] - $self["x"];
        $tdz = $track["z"] - $self["z"];
        $trackHitbox = max(0.0, self::horizontal($tdx, $tdz) - self::HITBOX_HALF);

        $yawToTarget = self::yawTo($self["x"], $self["z"], $track["x"], $track["z"]);
        $yawToMe = self::yawTo($decide["x"], $decide["z"], $self["x"], $self["z"]);
        $theirAimError = abs(self::wrapDegrees($yawToMe - $decide["yaw"]));

        $look = self::lookVector($decide["yaw"], $decide["pitch"]);
        $toMe = $dist > 0.0001 ? [-$dx / $dist, -$dy / $dist, -$dz / $dist] : [0.0, 0.0, 0.0];
        $theyFaceMe = $look[0] * $toMe[0] + $look[1] * $toMe[1] + $look[2] * $toMe[2];

        $hitboxDist = max(0.0, $hdist - self::HITBOX_HALF);
        $fightRange = $this->reach * (0.55 + 0.4 * $this->profile["reachUse"]);

        [$vx, $vy, $vz] = $this->velocity();
        $closing = $hdist > 0.0001 ? -(($vx * $dx + $vz * $dz) / $hdist) : 0.0;

        $ringR = (float) ($world["ringRadius"] ?? 0.0);
        $cx = (float) ($world["ringX"] ?? $self["x"]);
        $cz = (float) ($world["ringZ"] ?? $self["z"]);
        $myEdge = $ringR > 0 ? $ringR - self::horizontal($self["x"] - $cx, $self["z"] - $cz) : 99.0;
        $theirEdge = $ringR > 0 ? $ringR - self::horizontal($decide["x"] - $cx, $decide["z"] - $cz) : 99.0;
        $sumo = $this->mode === self::SUMO;

        $health = (float) $self["health"];
        $maxHealth = max(1.0, (float) $self["maxHealth"]);

        return [
            "dist" => $dist,
            "hdist" => $hdist,
            "dy" => $dy,
            "hitboxDist" => $hitboxDist,
            "trackHitbox" => $trackHitbox,
            "fightRange" => $fightRange,
            "inReach" => $trackHitbox <= $this->reach - 0.05 && abs($track["y"] - $self["y"]) < 2.2,
            "nearReach" => $hitboxDist <= $this->reach + 0.9,
            "far" => $hitboxDist > $this->reach + 3.0,
            "yawToTarget" => $yawToTarget,
            "theirAimError" => $theirAimError,
            "theyFaceMe" => $theyFaceMe,
            "closing" => $closing,
            "theyApproach" => $closing > 0.05,
            "theyRetreat" => $closing < -0.05,
            "theyStrafe" => $this->targetSideMotion($self),
            "theyAirborne" => !$decide["onGround"],
            "theySprint" => (bool) $decide["sprinting"],
            "theySneak" => (bool) $decide["sneaking"],
            "airborne" => !$self["onGround"],
            "selfVy" => (float) $self["vy"],
            "blocked" => (bool) $self["collidedH"],
            "myEdge" => $myEdge,
            "theirEdge" => $theirEdge,
            "edgeDanger" => $sumo ? self::clamp(1.0 - ($myEdge - 0.4) / $this->traits["edgeComfort"], 0.0, 1.0) : 0.0,
            "edgeChance" => $sumo ? self::clamp(1.0 - ($theirEdge - 0.4) / 2.2, 0.0, 1.0) : 0.0,
            "kbRisk" => $sumo ? $this->knockbackRisk($self, $decide, $world) : 0.0,
            "healthRatio" => $health / $maxHealth,
            "theirHealthRatio" => (float) $decide["health"] / max(1.0, (float) $decide["maxHealth"]),
            "sinceMyHit" => $this->tick - $this->lastHitTick,
            "sinceHurt" => $this->tick - $this->lastHurtTick,
            "myCombo" => $this->myCombo,
            "theirCombo" => $this->theirCombo,
            "theyHurt" => $this->tick < $this->targetHurtUntil || (int) $decide["hurtTicks"] > 0,
            "hurtLeft" => max(0, $this->targetHurtUntil - $this->tick),
            "velocity" => [$vx, $vy, $vz],
            "inFight" => $hitboxDist <= $this->reach + 1.5,
            "roundAge" => $this->tick - $this->roundStartTick,
        ];
    }

    private function probePath(array $world, float $x, float $z): int {
        $probe = $world["pathAt"] ?? null;
        if (!$probe instanceof \Closure) return self::PATH_CLEAR;
        try {
            $r = $probe($x, $z);
            return is_int($r) && $r >= 0 && $r <= 3 ? $r : self::PATH_CLEAR;
        } catch (\Throwable $e) {
            $this->fail("pathAt", $e);
            return self::PATH_CLEAR;
        }
    }

    private function probeGround(array $world, float $x, float $z): bool {
        $probe = $world["groundAt"] ?? null;
        if (!$probe instanceof \Closure) return true;
        try {
            return (bool) $probe($x, $z);
        } catch (\Throwable $e) {
            $this->fail("groundAt", $e);
            return true;
        }
    }

    private function navigate(array $self, array $world, float $forward, float $strafe, array $s): array {
        $speed = self::horizontal($forward, $strafe);
        $result = ["forward" => $forward, "strafe" => $strafe, "jump" => false, "note" => ""];
        if ($speed < 0.15) return $result;

        [$wx, $wz] = self::inputToWorld($self["yaw"], $forward / $speed, $strafe / $speed);
        $near = $this->probePath($world, $self["x"] + $wx * 0.7, $self["z"] + $wz * 0.7);
        $far = $this->probePath($world, $self["x"] + $wx * 1.4, $self["z"] + $wz * 1.4);

        if (($near === self::PATH_STEP || ($far === self::PATH_STEP && $s["blocked"])) && !$s["airborne"]) {
            $result["jump"] = true;
            $result["note"] = "autojump";
            $this->telemetry["autojumps"]++;
            return $result;
        }

        if ($near === self::PATH_WALL || ($s["blocked"] && $near !== self::PATH_STEP)) {
            $leftYaw = $self["yaw"] - 90.0;
            [$lx, $lz] = self::inputToWorld($leftYaw, 1.0, 0.0);
            $leftOpen = $this->probePath($world, $self["x"] + $lx * 0.8, $self["z"] + $lz * 0.8) === self::PATH_CLEAR;
            $side = $leftOpen ? -1.0 : 1.0;
            $result["forward"] = min($forward, 0.2);
            $result["strafe"] = $side;
            $result["note"] = "wall slide";
            return $result;
        }

        if ($near === self::PATH_DROP && $this->mode !== self::SUMO) {
            $result["forward"] = min($forward, 0.0);
            $result["strafe"] = $strafe * 0.3;
            $result["note"] = "ledge";
        }
        return $result;
    }

    private function updateStuck(array $self, float $forward, float $strafe): void {
        $moved = self::horizontal($self["x"] - $this->lastPos[0], $self["z"] - $this->lastPos[1]);
        $this->lastPos = [$self["x"], $self["z"]];
        $trying = abs($forward) + abs($strafe) > 0.6;
        if ($trying && $moved < 0.02 && $self["onGround"]) $this->stuckTicks++;
        else $this->stuckTicks = max(0, $this->stuckTicks - 2);
        if ($this->stuckTicks > 12 && $this->tick >= $this->unstickUntil) {
            $this->unstickUntil = $this->tick + 10;
            $this->unstickDir = $this->chance(0.5) ? 1 : -1;
            $this->stuckTicks = 0;
            $this->telemetry["unsticks"]++;
        }
    }

    public const KB_TRAVEL = 2.3;

    private function knockbackRisk(array $self, array $target, array $world): float {
        $dx = $self["x"] - $target["x"];
        $dz = $self["z"] - $target["z"];
        $d = self::horizontal($dx, $dz);
        if ($d < 0.001 || $d > $this->reach + 1.5) return 0.0;
        $travel = self::KB_TRAVEL * (!empty($target["sprinting"]) ? 1.25 : 1.0);
        $risk = 0.0;
        foreach ([0.5, 1.0] as $part) {
            $x = $self["x"] + $dx / $d * $travel * $part;
            $z = $self["z"] + $dz / $d * $travel * $part;
            if (!$this->probeGround($world, $x, $z)) $risk = max($risk, $part);
        }
        return $risk;
    }

    private function openingTactic(array $s): ?string {
        return $s["roundAge"] <= 50 && !$s["inReach"] ? "sprint_in" : null;
    }

    private function want(float $f, float $s, bool $sp = false, bool $j = false, string|float $aim = "target", bool $click = true): array {
        return ["f" => $f, "s" => $s, "j" => $j, "sp" => $sp, "aim" => $aim, "click" => $click];
    }

    private function rangeForward(array $s, float $want, float $gain = 1.6): float {
        return self::clamp(($s["hitboxDist"] - $want) * $gain, -1.0, 1.0);
    }

    private function tIdle(array $s): array {
        return $this->want(0.0, 0.0, false, false, "target", false);
    }

    private function tApproach(array $s): array {
        return $this->want(1.0, $this->strafeDir * 0.2, $s["hitboxDist"] > 1.5, false, "target", $s["nearReach"]);
    }

    private function tSprintIn(array $s): array {
        return $this->want(1.0, 0.0, true, false, "lead", $s["nearReach"]);
    }

    private function tPressure(array $s): array {
        $f = $this->rangeForward($s, $s["fightRange"] - 0.5, 1.8);
        return $this->want(self::clamp($f, 0.0, 1.0), $this->strafeDir * 0.3, true);
    }

    private function tStrafeFight(array $s): array {
        if ($this->tick >= $this->strafeSwitchAt) {
            $this->strafeDir = $this->chance(0.75) ? -$this->strafeDir : $this->strafeDir;
            $base = 14.0 - 8.0 * $this->profile["strafeSkill"];
            $this->strafeSwitchAt = $this->tick + (int) round(max(4.0, $this->gaussian($base, $base * 0.35)));
        }
        $f = $this->rangeForward($s, $s["fightRange"] - 0.35, 1.8);
        $hop = !$s["airborne"] && $s["inReach"] && $this->chance($this->profile["critSkill"] * ($this->mode === self::MIDFIGHT ? 0.2 : 0.1) * (0.5 + $this->traits["jumpiness"]));
        return $this->want(self::clamp($f, 0.0, 1.0), 0.8 * $this->strafeDir, true, $hop);
    }

    private function tJumpIn(array $s): array {
        return $this->want(1.0, $this->strafeDir * 0.2, true, !$s["airborne"], "lead", true);
    }

    private function tEngage(array $s): array {
        $f = $this->rangeForward($s, $s["fightRange"] - 0.4);
        return $this->want(max($f, 0.0), $this->strafeDir * 0.35, true);
    }

    private function tStrafe(array $s, int $dir): array {
        $f = $this->rangeForward($s, $s["fightRange"] - 0.4, 1.4);
        return $this->want(max($f, 0.25), 0.6 * $dir, $f > 0.2);
    }

    private function tCircle(array $s): array {
        return $this->want(0.6, 0.45 * $this->strafeDir, true);
    }

    private function tWTap(array $s): array {
        $off = $this->tick < $this->wtapUntil;
        return $this->want($off ? 0.0 : 1.0, $this->strafeDir * 0.3, !$off, false, "target", true);
    }

    private function tAdSpam(array $s): array {
        if ($this->tick >= $this->strafeSwitchAt) {
            $this->strafeDir = -$this->strafeDir;
            $this->strafeSwitchAt = $this->tick + (int) round($this->between(2.0, 6.0));
        }
        $f = $this->rangeForward($s, $s["fightRange"] - 0.5, 1.3);
        return $this->want(max($f, 0.2), 0.7 * $this->strafeDir, $f > 0.2);
    }

    private function tJumpReset(array $s): array {
        return $this->want(1.0, $this->strafeDir * 0.2, true, !$s["airborne"] && $s["sinceHurt"] <= 2);
    }

    private function tCritJump(array $s): array {
        $falling = $s["airborne"] && $s["selfVy"] < 0.0;
        return $this->want(0.85, $this->strafeDir * 0.2, true, !$s["airborne"] && $s["hitboxDist"] < $this->reach + 0.5, "target", $falling || !$s["airborne"]);
    }

    private function tEdgeRecover(array $s, array $self, array $world): array {
        $cx = (float) ($world["ringX"] ?? $self["x"]);
        $cz = (float) ($world["ringZ"] ?? $self["z"]);
        [$f, $st] = self::worldToInput($self["yaw"], $cx - $self["x"], $cz - $self["z"]);
        $len = max(0.001, self::horizontal($f, $st));
        return $this->want($f / $len, $st / $len, false, false, "target", true);
    }

    private function tEdgePush(array $s): array {
        return $this->want(1.0, 0.0, true);
    }

    private function tDodge(array $s): array {
        return $this->want(0.2, 0.7 * $this->strafeDir, false, false, "target", true);
    }

    private function tComboLock(array $s): array {
        $f = $this->rangeForward($s, $s["fightRange"] - 0.4, 2.0);
        return $this->want(self::clamp($f, 0.0, 1.0), $this->strafeDir * 0.15, true);
    }

    private function tComboEscape(array $s): array {
        return $this->want(0.7, 0.6 * $this->strafeDir, true, !$s["airborne"] && $s["sinceHurt"] <= 3);
    }

    private function tReachPoke(array $s): array {
        $f = $this->rangeForward($s, $this->reach - 0.15, 3.0);
        return $this->want(max($f, 0.0), $this->strafeDir * 0.3, true);
    }

    private function tFeint(array $s): array {
        $elapsed = $this->tick - $this->tacticStarted;
        $dir = $elapsed < 5 ? $this->strafeDir : -$this->strafeDir;
        return $this->want(0.6, 0.6 * $dir, true, false, "target", true);
    }

    private function tSprintReset(array $s): array {
        $reset = $this->tick < $this->wtapUntil;
        return $this->want(1.0, $this->strafeDir * 0.3, !$reset);
    }

    private function tTrade(array $s): array {
        $f = $this->rangeForward($s, 2.0, 1.5);
        return $this->want(max($f, 0.0), 0.0, true);
    }

    private function tZigzag(array $s): array {
        if ($this->tick >= $this->strafeSwitchAt) {
            $this->strafeDir = -$this->strafeDir;
            $this->strafeSwitchAt = $this->tick + (int) round($this->between(5.0, 9.0));
        }
        return $this->want(1.0, 0.5 * $this->strafeDir, true, false, "target", $s["nearReach"]);
    }

    private function tChase(array $s): array {
        return $this->want(1.0, 0.0, true, $s["blocked"], "lead", $s["nearReach"]);
    }

    private function tCounterStrafe(array $s): array {
        $dir = $s["theyStrafe"] !== 0 ? $s["theyStrafe"] : $this->strafeDir;
        $f = $this->rangeForward($s, $s["fightRange"] - 0.4, 1.4);
        return $this->want(max($f, 0.3), 0.45 * $dir, $f > 0.2);
    }

    private function tJumpStrafe(array $s): array {
        return $this->want(0.7, 0.55 * $this->strafeDir, true, !$s["airborne"]);
    }


    private function tStutterStep(array $s): array {
        $on = (($this->tick - $this->tacticStarted) % 6) < 3;
        return $this->want($on ? 1.0 : 0.0, 0.0, $on);
    }

    private function tAngleCut(array $s, array $self, array $t): array {
        $rel = self::wrapDegrees($s["yawToTarget"] + 180.0 - $t["yaw"]);
        return $this->want(1.0, 0.45 * ($rel > 0 ? 1 : -1), true, false, "target", $s["nearReach"]);
    }

    private function tPunishWhiff(array $s): array {
        return $this->want(1.0, 0.0, true);
    }

    private function tSideStepEdge(array $s, array $self, array $world): array {
        $cx = (float) ($world["ringX"] ?? $self["x"]);
        $cz = (float) ($world["ringZ"] ?? $self["z"]);
        $toCenter = self::yawTo($self["x"], $self["z"], $cx, $cz);
        $rel = self::wrapDegrees($toCenter - $self["yaw"]);
        $dir = $rel > 0 ? -1 : 1;
        return $this->want(0.2, 1.0 * $dir, false, false, "target", true);
    }

    private function tWallSlide(array $s): array {
        return $this->want(0.3, (float) $this->unstickDir, false, false, "target", $s["inReach"]);
    }

    private function runTactic(string $name, array $s, array $self, array $t, array $world): array {
        return match ($name) {
            "approach" => $this->tApproach($s),
            "sprint_in" => $this->tSprintIn($s),
            "strafe_fight" => $this->tStrafeFight($s),
            "jump_in" => $this->tJumpIn($s),
            "pressure" => $this->tPressure($s),
            "engage" => $this->tEngage($s),
            "strafe_left" => $this->tStrafe($s, -1),
            "strafe_right" => $this->tStrafe($s, 1),
            "circle" => $this->tCircle($s),
            "w_tap" => $this->tWTap($s),
            "ad_spam" => $this->tAdSpam($s),
            "jump_reset" => $this->tJumpReset($s),
            "crit_jump" => $this->tCritJump($s),
            "edge_recover" => $this->tEdgeRecover($s, $self, $world),
            "edge_push" => $this->tEdgePush($s),
            "dodge" => $this->tDodge($s),
            "combo_lock" => $this->tComboLock($s),
            "combo_escape" => $this->tComboEscape($s),
            "reach_poke" => $this->tReachPoke($s),
            "feint" => $this->tFeint($s),
            "sprint_reset" => $this->tSprintReset($s),
            "trade" => $this->tTrade($s),
            "zigzag" => $this->tZigzag($s),
            "chase" => $this->tChase($s),
            "counter_strafe" => $this->tCounterStrafe($s),
            "jump_strafe" => $this->tJumpStrafe($s),
            "stutter_step" => $this->tStutterStep($s),
            "angle_cut" => $this->tAngleCut($s, $self, $t),
            "punish_whiff" => $this->tPunishWhiff($s),
            "side_step_edge" => $this->tSideStepEdge($s, $self, $world),
            "wall_slide" => $this->tWallSlide($s),
            default => $this->tIdle($s),
        };
    }

    private function score(string $name, array $s): float {
        $p = $this->profile;
        $agg = self::clamp($p["aggression"] + 0.25 * ($this->confidence - 0.5) + 0.2 * $this->tilt, 0.0, 1.0);
        $sumo = $this->mode === self::SUMO;
        $mid = $this->mode === self::MIDFIGHT;
        $inFight = $s["nearReach"];
        $lowHp = !$sumo && $s["healthRatio"] < 0.3;

        $score = match ($name) {
            "idle" => 0.01,
            "approach" => !$inFight && !$s["far"] ? 1.0 : 0.0,
            "sprint_in" => $s["far"] ? 1.3 : (!$inFight ? 0.9 : 0.0),
            "pressure" => $inFight ? ($sumo ? 0.9 + $agg * 0.6 : 0.5 + $agg * 0.3) : 0.0,
            "strafe_fight" => !$sumo && $s["inReach"] ? 1.1 + $p["strafeSkill"] * 0.6 : 0.0,
            "jump_in" => !$sumo && !$s["airborne"] && $s["hitboxDist"] > $this->reach + 0.2 && $s["hitboxDist"] < $this->reach + 1.6 ? 0.4 + $p["critSkill"] * 1.5 : 0.0,
            "engage" => $inFight ? 0.6 : 0.0,
            "strafe_left", "strafe_right" => $s["inReach"] ? 0.12 + $p["strafeSkill"] * 0.3 : 0.0,
            "circle" => $s["inReach"] && $s["theyApproach"] ? $p["strafeSkill"] * 0.15 : 0.0,
            "w_tap" => $s["sinceMyHit"] <= 2 && !$s["airborne"] ? $p["wtapSkill"] * 1.3 : 0.0,
            "ad_spam" => $s["inReach"] && $s["theyFaceMe"] > 0.85 ? $p["strafeSkill"] * 0.35 : 0.0,
            "jump_reset" => $s["sinceHurt"] <= 2 && !$s["airborne"] ? $p["jumpReset"] * 1.5 : 0.0,
            "crit_jump" => !$sumo && $s["inReach"] && !$s["airborne"] ? $p["critSkill"] * ($mid ? 1.0 : 0.7) * (0.5 + $this->traits["jumpiness"]) : 0.0,
            "edge_recover" => $sumo ? max($s["edgeDanger"], $s["kbRisk"]) * (0.7 + $p["edgeSense"]) * 1.6 : 0.0,
            "edge_push" => $sumo && $s["edgeChance"] > 0.3 && $inFight ? $s["edgeChance"] * (0.8 + $agg) : 0.0,
            "dodge" => $s["inReach"] && $s["theyFaceMe"] > 0.95 && $s["theirAimError"] < 8 ? $p["strafeSkill"] * 0.25 : 0.0,
            "combo_lock" => $s["myCombo"] >= 2 ? 0.6 + $p["comboSkill"] * 0.8 : 0.0,
            "combo_escape" => $s["theirCombo"] >= 2 ? 0.4 + $p["comboEscape"] * 0.9 : 0.0,
            "reach_poke" => $inFight && !$s["theyApproach"] ? 0.2 + $p["reachUse"] * 0.3 : 0.0,
            "feint" => $s["inReach"] ? $p["strafeSkill"] * 0.12 : 0.0,
            "sprint_reset" => $s["sinceMyHit"] <= 1 ? $p["wtapSkill"] * 0.9 : 0.0,
            "trade" => !$sumo && $s["inReach"] && $s["healthRatio"] > $s["theirHealthRatio"] + 0.15 ? 0.55 + $agg * 0.2 : 0.0,
            "zigzag" => !$inFight && $s["hitboxDist"] < $this->reach + 5.0 && $s["theyFaceMe"] > 0.8 ? $p["strafeSkill"] * 0.35 : 0.0,
            "chase" => $s["hitboxDist"] > $s["fightRange"] ? ($s["theyRetreat"] ? 1.1 : 0.6) + $agg * 0.4 : 0.0,
            "counter_strafe" => $s["inReach"] && $s["theyStrafe"] !== 0 ? $p["strafeSkill"] * 0.4 : 0.0,
            "jump_strafe" => $mid && $s["inReach"] ? $p["strafeSkill"] * 0.25 * (0.5 + $this->traits["jumpiness"]) : 0.0,
            "stutter_step" => $s["inReach"] && !$s["theyApproach"] ? $p["wtapSkill"] * 0.2 : 0.0,
            "angle_cut" => !$inFight && $s["theyFaceMe"] < 0.5 ? 0.35 + $agg * 0.2 : 0.0,
            "punish_whiff" => $s["inReach"] && $s["theyFaceMe"] > 0.9 && $s["sinceHurt"] > 12 && $s["sinceMyHit"] > 12 ? 0.3 + $agg * 0.2 : 0.0,
            "side_step_edge" => $sumo && $s["edgeDanger"] > 0.4 && $s["theyApproach"] && $s["theySprint"] ? $p["edgeSense"] * 0.9 : 0.0,
            "wall_slide" => $this->tick < $this->unstickUntil ? 2.0 : 0.0,
            default => 0.0,
        };

        if ($score <= 0) return 0.0;
        if ($this->training) $score *= $this->trainingBias($name);
        if ($this->markovUpdates > 40) $score *= $this->counterBonus($name);
        $score *= $this->banditFactor($name);

        $recent = array_count_values(array_slice($this->tacticHistory, -6));
        $score *= 1.0 / (1.0 + 0.2 * ($recent[$name] ?? 0));
        return max(0.0, $score);
    }

    private function trainingBias(string $name): float {
        $l = $this->learned;
        return match ($name) {
            "strafe_left", "strafe_right", "ad_spam", "counter_strafe", "circle", "strafe_fight" => 0.6 + $l["strafeRate"] * 1.2,
            "w_tap", "sprint_reset" => 0.6 + $l["wtapRate"] * 1.2,
            "jump_reset", "jump_strafe", "crit_jump" => 0.6 + ($l["jumpRate"] + $l["jumpResetRate"]) * 1.2,
            "chase", "sprint_in", "edge_push", "trade", "pressure" => 0.6 + $l["aggression"] * 0.9,
            "edge_recover", "side_step_edge" => 0.6 + $l["edgeCaution"] * 0.9,
            default => 1.0,
        };
    }

    private function choose(array $s, array $self, array $t, array $world): void {
        $forced = $this->forcedTactic($s);
        if ($forced !== null) {
            $this->commit($forced[0], $forced[1], $forced[2]);
            return;
        }
        if ($this->tick < $this->tacticUntil) return;

        $opening = $this->openingTactic($s);
        if ($opening !== null) {
            $this->commit($opening, 8, "opening rush");
            return;
        }

        $scores = [];
        foreach (self::TACTICS as $name) {
            $v = $this->score($name, $s);
            if ($v <= 0) continue;
            $scores[$name] = $v * $this->between(0.88, 1.12);
        }
        if ($scores === []) {
            $this->commit($s["inFight"] ? "pressure" : "approach", 6, "nothing scored");
            return;
        }
        arsort($scores);
        $keys = array_keys($scores);
        $best = (string) $keys[0];
        if (count($keys) > 1 && $this->chance($this->profile["mistakes"])) {
            $best = (string) $keys[1];
            $this->reason = "mistake: " . $best . " instead of " . $keys[0];
        } else {
            $this->reason = sprintf("%s %.2f > %s", $best, $scores[$best], $keys[1] ?? "-");
        }
        $ticks = (int) round(self::clamp($this->baseCommit($best) * $this->between(0.8, 1.3), self::MIN_COMMIT, self::MAX_COMMIT));
        $this->commit($best, $ticks, $this->reason);
    }

    private function forcedTactic(array $s): ?array {
        $p = $this->profile;
        if ($this->tick < $this->unstickUntil) return ["wall_slide", 2, "unsticking"];
        if ($this->mode === self::SUMO && max($s["edgeDanger"], $s["kbRisk"]) > 0.7 && $this->tactic !== "edge_recover" && $this->chance($p["edgeSense"])) {
            return ["edge_recover", 10, "edge danger " . round(max($s["edgeDanger"], $s["kbRisk"]), 2)];
        }
        if ($s["sinceHurt"] === 0 && !$s["airborne"] && $this->chance($p["jumpReset"])) {
            $this->jumpQueuedAt = $this->tick;
            return ["jump_reset", 4, "jump reset"];
        }
        if ($s["sinceMyHit"] === 0 && $this->chance($p["wtapSkill"])) {
            $this->wtapUntil = $this->tick + (int) round($this->between(1.0, 3.0));
            return [$this->chance(0.5) ? "w_tap" : "sprint_reset", 5, "w-tap after a hit"];
        }
        return null;
    }

    private function baseCommit(string $name): float {
        return match ($name) {
            "w_tap", "sprint_reset", "jump_reset" => 5.0,
            "ad_spam", "stutter_step", "feint" => 12.0,
            "edge_recover", "side_step_edge" => 10.0,
            "sprint_in", "chase", "zigzag", "approach" => 12.0,
            "pressure", "combo_lock" => 10.0,
            "strafe_fight" => 8.0,
            "jump_in" => 5.0,
            "strafe_left", "strafe_right", "circle", "counter_strafe" => 7.0,
            default => 9.0,
        };
    }

    private function commit(string $name, int $ticks, string $reason): void {
        if ($name !== $this->tactic) {
            $this->closeExchange($this->tactic);
            $this->tacticStarted = $this->tick;
            $this->tacticHistory[] = $name;
            if (count($this->tacticHistory) > 30) array_shift($this->tacticHistory);
            if ($name === "strafe_left" || $name === "strafe_right") $this->strafeDir = $name === "strafe_left" ? -1 : 1;
            $this->telemetry["tactics"][$name] = ($this->telemetry["tactics"][$name] ?? 0) + 1;
        }
        $this->tactic = $name;
        $this->tacticUntil = $this->tick + max(1, $ticks);
        $this->reason = $reason;
    }

    private function updateMood(array $s): void {
        $this->confidence = self::clamp($this->confidence + ($this->myCombo - $this->theirCombo) * 0.002, 0.0, 1.0);
        if ($this->theirCombo >= 3) $this->tilt = self::clamp($this->tilt + 0.02, 0.0, 1.0);
        else $this->tilt = self::clamp($this->tilt - 0.004, 0.0, 1.0);
        if (!$s["inFight"]) $this->confidence += (0.5 - $this->confidence) * 0.01;
    }

    private function shapeMovement(array $raw, array $s, array $self, array $world): array {
        $rampUp = $s["airborne"] ? 0.2 : 0.45;
        $rampDown = $s["airborne"] ? 0.12 : 0.55;

        $tf = self::clamp((float) $raw["f"], -1.0, 1.0);
        $ts = self::clamp((float) $raw["s"], -1.0, 1.0);
        $cap = $s["inReach"] ? ($this->mode === self::SUMO ? 0.7 : 0.85) : ($s["nearReach"] ? 0.45 : 0.3);
        if (in_array($this->tactic, self::SURVIVAL, true)) $cap = 1.0;
        $ts = self::clamp($ts, -$cap, $cap);

        if (!$s["inReach"] && $tf < 0.8 && !in_array($this->tactic, self::SURVIVAL, true)) $tf = 1.0;

        $this->forward = self::approach($this->forward, $tf, abs($tf) > abs($this->forward) ? $rampUp : $rampDown);
        $this->strafe = self::approach($this->strafe, $ts, abs($ts) > abs($this->strafe) ? $rampUp : $rampDown);

        if ($this->tick >= $this->strafeSwitchAt && !in_array($this->tactic, ["ad_spam", "zigzag", "feint"], true)) {
            $interval = $this->training ? $this->learned["strafeSwitchTicks"] : 20.0 - 10.0 * $this->profile["strafeSkill"];
            $this->strafeSwitchAt = $this->tick + (int) round(max(5.0, $this->gaussian($interval, $interval * 0.3)));
            $this->strafeDir = $this->chance(0.35 + 0.15 * ($this->traits["favouriteSide"] === $this->strafeDir ? 0 : 1)) ? -$this->strafeDir : $this->strafeDir;
        }

        $sprint = (bool) $raw["sp"] && $this->forward > 0.5;
        $jump = (bool) $raw["j"];

        $nav = $this->navigate($self, $world, $this->forward, $this->strafe, $s);
        $this->forward = $nav["forward"];
        $this->strafe = $nav["strafe"];
        if ($nav["jump"]) $jump = true;

        if (!$s["airborne"] && $s["dy"] > 0.7 && $s["hdist"] < 4.0 && $this->forward > 0.3) {
            $jump = true;
            $nav["note"] = "climb";
        }

        if (!$s["airborne"] && $sprint && $s["hitboxDist"] > 6.0 && $nav["note"] === "" && $s["edgeDanger"] < 0.2 && $this->chance(0.2)) {
            $jump = true;
            $this->telemetry["sprintJumps"]++;
        }

        if ($this->mode === self::SUMO) {
            [$wx, $wz] = self::inputToWorld($self["yaw"], $this->forward, $this->strafe);
            $len = self::horizontal($wx, $wz);
            if ($len > 0.1 && $this->tactic !== "edge_push") {
                $aheadX = $self["x"] + $wx / $len * 1.2;
                $aheadZ = $self["z"] + $wz / $len * 1.2;
                if (!$this->probeGround($world, $aheadX, $aheadZ)) {
                    $this->forward *= 0.15;
                    $this->strafe *= 0.15;
                    $sprint = false;
                    $this->telemetry["edgeSaves"]++;
                }
            }
            if ($s["edgeDanger"] > 0.9) $jump = $nav["jump"];
        }

        if ($this->jumpQueuedAt >= 0 && $this->tick - $this->jumpQueuedAt <= 2 && !$s["airborne"]) {
            $jump = true;
            $this->jumpQueuedAt = -1;
        }

        if ($this->tick < $this->staggerUntil) {
            $this->forward *= 0.4;
            $this->strafe *= 0.4;
            $sprint = false;
        }

        $this->updateStuck($self, $this->forward, $this->strafe);

        return [
            "forward" => self::clamp($this->forward, -1.0, 1.0),
            "strafe" => self::clamp($this->strafe, -1.0, 1.0),
            "sprint" => $sprint,
            "jump" => $jump && !$s["airborne"],
            "nav" => $nav["note"],
        ];
    }

    private function aim(array $raw, array $s, array $self, array $track): array {
        $mode = $raw["aim"];
        $pred = $this->predict($track, $this->profile["predict"]);
        $targetYaw = self::yawTo($self["x"], $self["z"], $pred["x"], $pred["z"]);
        if ($mode === "away") {
            $targetYaw = self::wrapDegrees($s["yawToTarget"] + 180.0 + 25.0 * $this->strafeDir);
        } elseif (is_float($mode)) {
            $targetYaw = $mode;
        }

        $eye = $self["y"] + self::EYE_HEIGHT;
        $chest = $track["y"] + 1.15 + $this->traits["headBob"] * sin($this->noisePhase * 0.4);
        $targetPitch = $mode === "away" ? 8.0 : self::pitchTo($self["x"], $eye, $self["z"], $pred["x"], $chest, $pred["z"]);

        $this->noisePhase += 0.33 + $this->rand() * 0.1;
        $steady = $s["inReach"] ? 0.55 : 1.0;
        $noise = $this->profile["aimNoise"] * $steady * (1.0 + $this->fatigue + 0.6 * $this->tilt);
        $targetYaw += self::smoothNoise($this->noisePhase) * $noise;
        $targetPitch += self::smoothNoise($this->noisePhase * 1.3 + 4.0) * $noise * 0.35;

        if ($this->tick < $this->mistakeUntil) {
            $targetYaw += $this->mistakeYaw;
        } elseif ($this->chance($this->profile["mistakes"] * 0.04)) {
            $this->mistakeUntil = $this->tick + (int) round($this->between(3.0, 7.0));
            $this->mistakeYaw = $this->between(-20.0, 20.0);
        }

        $error = self::wrapDegrees($targetYaw - $self["yaw"]);
        if ($this->overshootYaw === null && abs($error) > 35.0 && $this->chance($this->profile["overshoot"])) {
            $this->overshootYaw = self::wrapDegrees($targetYaw + self::sign($error) * $this->between(6.0, 16.0));
        }
        if ($this->overshootYaw !== null) {
            $toOvershoot = self::wrapDegrees($this->overshootYaw - $self["yaw"]);
            if (abs($toOvershoot) < 3.0 || self::sign($toOvershoot) !== self::sign($error)) $this->overshootYaw = null;
            else $error = $toOvershoot;
        }

        $max = $this->profile["turnSpeed"] * (1.0 - 0.3 * $this->fatigue);
        $accel = $this->profile["turnAccel"];
        $desired = self::clamp($error * 0.5, -$max, $max);
        $this->yawVel = self::approach($this->yawVel, $desired, $accel);
        if (abs($error) < abs($this->yawVel)) $this->yawVel = $error;

        $pitchError = $targetPitch - $self["pitch"];
        $pitchDesired = self::clamp($pitchError * 0.4, -$max * 0.6, $max * 0.6);
        $this->pitchVel = self::approach($this->pitchVel, $pitchDesired, $accel * 0.7);
        if (abs($pitchError) < abs($this->pitchVel)) $this->pitchVel = $pitchError;

        $yaw = self::wrapDegrees($self["yaw"] + $this->yawVel);
        $pitch = self::clamp($self["pitch"] + $this->pitchVel, -89.0, 89.0);
        $live = self::yawTo($self["x"], $self["z"], $track["x"], $track["z"]);
        return ["yaw" => $yaw, "pitch" => $pitch, "aimError" => abs(self::wrapDegrees($live - $yaw))];
    }

    private function click(array $raw, array $s, float $aimError): array {
        $this->telemetry["thinks"]++;
        if ($s["inReach"]) $this->telemetry["inReach"]++;
        if (!$raw["click"]) return ["attack" => false, "swing" => false];

        $second = intdiv($this->tick, 20);
        if ($second !== $this->clickSecond) {
            $this->clickSecond = $second;
            $this->clicksThisSecond = 0;
        }

        if ($s["inReach"] && $s["hurtLeft"] > 1 && $this->chance($this->profile["hurtSync"])) {
            $this->nextClickTick = max($this->nextClickTick, $this->tick + $s["hurtLeft"]);
            return ["attack" => false, "swing" => false];
        }

        if ($this->tick < $this->nextClickTick) return ["attack" => false, "swing" => false];

        if ($this->mode !== self::SUMO && $s["airborne"] && $s["selfVy"] > 0.0 && $s["inReach"] && $this->chance($this->profile["critSkill"])) {
            return ["attack" => false, "swing" => false];
        }

        [$mean, $sd] = $this->profile["cps"];
        $cps = self::clamp($this->gaussian($mean * $this->traits["clickRhythm"], $sd) * (1.0 - 0.2 * $this->fatigue), 2.0, 20.0);
        $gap = 20.0 / $cps;
        switch ($this->profile["pattern"]) {
            case "butterfly":
                $gap = $this->burstLeft > 0 ? 1.0 : $gap * 1.6;
                $this->burstLeft = $this->burstLeft > 0 ? 0 : 1;
                break;
            case "jitter":
                if ($this->burstLeft > 0) {
                    $this->burstLeft--;
                    $gap *= 0.6;
                } elseif ($this->chance(0.08)) {
                    $this->burstLeft = (int) round($this->between(2.0, 5.0));
                }
                break;
        }
        $this->nextClickTick = $this->tick + max(1, (int) round($gap));

        if ($this->clicksThisSecond >= 20) return ["attack" => false, "swing" => false];
        $this->clicksThisSecond++;
        $this->telemetry["clicks"]++;

        $width = rad2deg(atan2(self::HITBOX_HALF + 0.1, max(0.3, $s["trackHitbox"] + self::HITBOX_HALF)));
        $cone = $width + 12.0;
        $canHit = $s["inReach"] && $aimError <= $cone;
        if ($canHit) $this->telemetry["attacks"]++;
        elseif ($s["inReach"]) $this->telemetry["aimMisses"]++;
        return ["attack" => $canHit, "swing" => true];
    }

    public function think(array $self, array $target, array $world, int $tick): array {
        try {
            $this->tick = $tick;
            $self = self::sanitize($self, self::selfDefaults());
            $target = self::sanitize($target, self::targetDefaults());
            $this->remember($target);
            $decide = $this->decisionView() ?: $target;
            $track = $this->trackingView() ?: $target;

            $this->fatigue = self::clamp($this->fatigue + 0.0002, 0.0, 0.3);
            $s = $this->analyse($self, $decide, $track, $world);
            $this->updateMood($s);
            $this->choose($s, $self, $decide, $world);
            $raw = $this->runTactic($this->tactic, $s, $self, $decide, $world);
            $move = $this->shapeMovement($raw, $s, $self, $world);
            $look = $this->aim($raw, $s, $self, $track);
            $clk = $this->click($raw, $s, $look["aimError"]);
            $this->telemetry["distanceSum"] += $s["trackHitbox"];
            $this->telemetry["strafeSum"] += abs($move["strafe"]);
            if ($move["jump"]) $this->telemetry["jumps"]++;

            $intent = [
                "forward" => $move["forward"],
                "strafe" => $move["strafe"],
                "jump" => $move["jump"],
                "sprint" => $move["sprint"],
                "yaw" => $look["yaw"],
                "pitch" => $look["pitch"],
                "attack" => $clk["attack"],
                "swing" => $clk["swing"],
                "tactic" => $this->tactic,
                "reason" => $move["nav"] !== "" ? $this->reason . " (" . $move["nav"] . ")" : $this->reason,
                "distance" => round($s["trackHitbox"], 2),
            ];
            return self::validIntent($intent) ? $intent : $this->safeIntent($self, "invalid intent");
        } catch (\Throwable $e) {
            $this->fail("think", $e);
            return $this->safeIntent($self, "error: " . $e->getMessage());
        }
    }

    public function onBotHitTarget(int $tick): void {
        try {
            $this->lastHitTick = $tick;
            $this->targetHurtUntil = $tick + self::HURT_TIME;
            $this->myCombo++;
            $this->theirCombo = 0;
            $this->exchangeGiven++;
            $this->telemetry["hitsLanded"]++;
            $this->tilt = max(0.0, $this->tilt - 0.1);
        } catch (\Throwable $e) {
            $this->fail("onBotHitTarget", $e);
        }
    }

    public function onBotHurt(int $tick): void {
        try {
            $this->lastHurtTick = $tick;
            $this->theirCombo++;
            $this->myCombo = 0;
            $this->exchangeTaken++;
            $this->staggerUntil = $tick + 2;
            $this->overshootYaw = null;
            $this->telemetry["hitsTaken"]++;
        } catch (\Throwable $e) {
            $this->fail("onBotHurt", $e);
        }
    }

    public function onAttackRejected(string $why): void {
        $this->telemetry["rejected"][$why] = ($this->telemetry["rejected"][$why] ?? 0) + 1;
    }

    public function onRoundStart(int $tick = 0): void {
        $this->reset();
        $this->roundStartTick = $tick;
        $this->resetTelemetry();
        $this->reason = "round start";
    }

    public function onRoundEnd(?bool $botWon): void {
        $this->learned["duels"]++;
        if ($botWon === true) $this->learned["wins"]++;
        if ($botWon === false) $this->learned["losses"]++;
        $this->closeExchange($this->tactic);
        $this->reason = $botWon === null ? "draw" : ($botWon ? "won the round" : "lost the round");
    }

    private const LEARN_RATE = 0.02;
    private const LEARN_RATE_EVENT = 0.08;

    public function observeTarget(array $obs, array $botPos): array {
        try {
            $prev = $this->lastTargetSnap;
            $this->lastTargetSnap = $obs;
            if ($prev === []) return [];
            $this->learned["samples"]++;

            $dx = (float) $obs["x"] - (float) $prev["x"];
            $dz = (float) $obs["z"] - (float) $prev["z"];
            $speed = self::horizontal($dx, $dz);
            $inputs = self::deriveInputs($dx, $dz, (float) ($obs["yaw"] ?? 0.0));
            $dist = self::horizontal((float) $obs["x"] - (float) $botPos["x"], (float) $obs["z"] - (float) $botPos["z"]);
            $yawToBot = self::yawTo((float) $obs["x"], (float) $obs["z"], (float) $botPos["x"], (float) $botPos["z"]);
            $aimErr = abs(self::wrapDegrees($yawToBot - (float) ($obs["yaw"] ?? 0.0)));
            $turn = abs(self::wrapDegrees((float) ($obs["yaw"] ?? 0.0) - (float) ($prev["yaw"] ?? 0.0)));

            $this->ema("preferredDistance", $dist, $dist < 6.0 ? self::LEARN_RATE : 0.0);
            $this->ema("strafeRate", ($inputs["left"] || $inputs["right"]) ? 1.0 : 0.0, self::LEARN_RATE);
            $this->ema("sprintRatio", !empty($obs["sprinting"]) ? 1.0 : 0.0, self::LEARN_RATE);
            $this->ema("sneakRate", !empty($obs["sneaking"]) ? 1.0 : 0.0, self::LEARN_RATE * 0.5);
            $jumped = !empty($prev["onGround"]) && empty($obs["onGround"]) && ((float) $obs["y"] - (float) $prev["y"]) > 0.05;
            $this->ema("jumpRate", $jumped ? 1.0 : 0.0, self::LEARN_RATE);
            if ($turn > 0.5) $this->ema("turnSpeed", $turn, self::LEARN_RATE);
            if ($dist < 4.5) $this->ema("aimError", $aimErr, self::LEARN_RATE * 0.5);

            $pd = self::horizontal((float) $prev["x"] - (float) $botPos["x"], (float) $prev["z"] - (float) $botPos["z"]);
            $closing = $pd - $dist;
            if ($closing > 0.02) $this->ema("approachSpeed", $speed, self::LEARN_RATE);
            if (abs($closing) > 0.02) $this->ema("aggression", $closing > 0 ? 1.0 : 0.0, self::LEARN_RATE * 0.5);

            $side = $inputs["left"] ? -1 : ($inputs["right"] ? 1 : 0);
            $this->sideSince++;
            if ($side !== 0 && $side !== $this->lastSide) {
                if ($this->lastSide !== 0) $this->ema("strafeSwitchTicks", (float) $this->sideSince, self::LEARN_RATE_EVENT);
                $this->lastSide = $side;
                $this->sideSince = 0;
            }

            if (isset($obs["edgeDistance"]) && (float) $obs["edgeDistance"] < 2.0) {
                $this->ema("edgeCaution", $closing < 0 || $speed < 0.05 ? 1.0 : 0.0, self::LEARN_RATE);
            }

            $this->clampLearned();
            if ($this->training) $this->profile = $this->trainedProfile();

            $facts = ["inputs" => $inputs, "closing" => $closing, "speed" => $speed, "jumped" => $jumped, "distance" => $dist, "aimError" => $aimErr];
            $this->updateMarkov(self::keyState($inputs, $jumped));
            $this->updateStyle($facts, $obs);
            $next = $this->predictNextKeys();
            return $facts + [
                "turn" => $turn,
                "facing" => cos(deg2rad($aimErr)),
                "keyState" => self::keyLabel($this->lastKeyState),
                "predictedNext" => $next["label"],
                "predictedProb" => round($next["prob"], 2),
                "style" => $this->styleLabel(),
            ];
        } catch (\Throwable $e) {
            $this->fail("observeTarget", $e);
            return [];
        }
    }

    public function learnPlayerHit(int $ticksSinceLastHit, int $combo, bool $critical, bool $wtap, float $hitDistance): void {
        try {
            if ($ticksSinceLastHit > 0 && $ticksSinceLastHit < 40) {
                $cps = self::clamp(20.0 / $ticksSinceLastHit, 1.0, 20.0);
                $this->ema("cps", $cps, self::LEARN_RATE_EVENT);
                $this->ema("cpsSpread", abs($cps - $this->learned["cps"]), self::LEARN_RATE_EVENT);
            }
            $this->ema("comboLength", (float) $combo, self::LEARN_RATE_EVENT);
            $this->ema("critRate", $critical ? 1.0 : 0.0, self::LEARN_RATE_EVENT);
            $this->ema("wtapRate", $wtap ? 1.0 : 0.0, self::LEARN_RATE_EVENT);
            if ($hitDistance > 0.0) $this->ema("hitDistance", $hitDistance, self::LEARN_RATE_EVENT);
            $this->clampLearned();
        } catch (\Throwable $e) {
            $this->fail("learnPlayerHit", $e);
        }
    }

    public function learnPlayerReaction(bool $jumpedWithinFourTicks, int $reactionTicks, bool $pushedTowardsEdge): void {
        try {
            $this->ema("jumpResetRate", $jumpedWithinFourTicks ? 1.0 : 0.0, self::LEARN_RATE_EVENT);
            if ($reactionTicks > 0 && $reactionTicks < 30) $this->ema("reactionTicks", (float) $reactionTicks, self::LEARN_RATE_EVENT);
            if ($this->mode === self::SUMO) $this->ema("ringPushRate", $pushedTowardsEdge ? 1.0 : 0.0, self::LEARN_RATE_EVENT);
            $this->clampLearned();
        } catch (\Throwable $e) {
            $this->fail("learnPlayerReaction", $e);
        }
    }

    private function ema(string $key, float $value, float $rate): void {
        if ($rate <= 0.0 || !is_finite($value) || !isset($this->learned[$key])) return;
        $this->learned[$key] = $this->learned[$key] + ($value - $this->learned[$key]) * $rate;
    }

    public static function deriveInputs(float $dx, float $dz, float $yaw): array {
        $speed = self::horizontal($dx, $dz);
        if ($speed < 0.01) return ["forward" => false, "backward" => false, "left" => false, "right" => false];
        [$along, $side] = self::worldToInput($yaw, $dx / $speed, $dz / $speed);
        return ["forward" => $along > 0.35, "backward" => $along < -0.35, "left" => $side < -0.35, "right" => $side > 0.35];
    }

    public static function describe(array $facts): string {
        if ($facts === []) return "";
        $in = $facts["inputs"] ?? [];
        $keys = [];
        foreach (["forward" => "W", "left" => "A", "backward" => "S", "right" => "D"] as $k => $label) {
            if (!empty($in[$k])) $keys[] = $label;
        }
        $moving = $keys === [] ? "standing still" : "holding " . implode("+", $keys);
        $bps = round(($facts["speed"] ?? 0.0) * 20.0, 1);
        $dist = round($facts["distance"] ?? 0.0, 1);
        $facing = round($facts["facing"] ?? 0.0, 2);
        $c = (float) ($facts["closing"] ?? 0.0);
        $closing = $c > 0.02 ? "closing in" : ($c < -0.02 ? "backing off" : "holding distance");
        $jump = !empty($facts["jumped"]) ? ", jumped" : "";
        $predict = isset($facts["predictedNext"]) ? " | next likely " . $facts["predictedNext"] . " (" . (int) round(($facts["predictedProb"] ?? 0) * 100) . "%), style " . ($facts["style"] ?? "?") : "";
        return "Player is $moving at {$bps} b/s, {$dist} blocks away, $closing, facing bot $facing$jump$predict";
    }

    private const KEY_STATES = 32;
    private const MARKOV_DECAY = 0.995;

    private array $markov = [];
    private int $lastKeyState = 0;
    private int $markovUpdates = 0;

    public static function keyState(array $inputs, bool $jumped): int {
        return (!empty($inputs["forward"]) ? 1 : 0) | (!empty($inputs["backward"]) ? 2 : 0)
            | (!empty($inputs["left"]) ? 4 : 0) | (!empty($inputs["right"]) ? 8 : 0) | ($jumped ? 16 : 0);
    }

    public static function keyLabel(int $state): string {
        $parts = [];
        if ($state & 1) $parts[] = "W";
        if ($state & 4) $parts[] = "A";
        if ($state & 2) $parts[] = "S";
        if ($state & 8) $parts[] = "D";
        if ($state & 16) $parts[] = "jump";
        return $parts === [] ? "idle" : implode("+", $parts);
    }

    private function updateMarkov(int $next): void {
        $prev = $this->lastKeyState;
        $this->lastKeyState = $next;
        $row = $this->markov[$prev] ?? [];
        foreach ($row as $k => $v) {
            $row[$k] = $v * self::MARKOV_DECAY;
            if ($row[$k] < 0.01) unset($row[$k]);
        }
        $row[$next] = ($row[$next] ?? 0.0) + 1.0;
        $this->markov[$prev] = $row;
        $this->markovUpdates++;
    }

    public function predictNextKeys(): array {
        $row = $this->markov[$this->lastKeyState] ?? [];
        $total = array_sum($row);
        if ($total <= 0.0) return ["state" => $this->lastKeyState, "prob" => 0.0, "label" => self::keyLabel($this->lastKeyState)];
        arsort($row);
        $state = (int) array_key_first($row);
        return ["state" => $state, "prob" => $row[$state] / $total, "label" => self::keyLabel($state)];
    }

    private function predictedTendencies(): array {
        $row = $this->markov[$this->lastKeyState] ?? [];
        $total = array_sum($row);
        $out = ["left" => 0.0, "right" => 0.0, "jump" => 0.0, "forward" => 0.0, "backward" => 0.0];
        if ($total <= 0.0) return $out;
        foreach ($row as $state => $count) {
            $p = $count / $total;
            if ($state & 1) $out["forward"] += $p;
            if ($state & 2) $out["backward"] += $p;
            if ($state & 4) $out["left"] += $p;
            if ($state & 8) $out["right"] += $p;
            if ($state & 16) $out["jump"] += $p;
        }
        return $out;
    }

    private array $style = ["rusher" => 0.3, "strafer" => 0.3, "camper" => 0.3, "jumper" => 0.2, "edgeHugger" => 0.2, "spammer" => 0.3, "tracker" => 0.4];
    private const STYLE_RATE = 0.015;

    private function updateStyle(array $facts, array $obs): void {
        $in = $facts["inputs"] ?? [];
        $closing = (float) ($facts["closing"] ?? 0.0);
        $this->styleEma("rusher", !empty($in["forward"]) && $closing > 0.02 ? 1.0 : 0.0);
        $this->styleEma("strafer", !empty($in["left"]) || !empty($in["right"]) ? 1.0 : 0.0);
        $this->styleEma("camper", ((float) ($facts["speed"] ?? 0.0) < 0.03 || $closing < -0.03) ? 1.0 : 0.0);
        $this->styleEma("jumper", !empty($facts["jumped"]) ? 1.0 : 0.0);
        if (isset($obs["edgeDistance"])) $this->styleEma("edgeHugger", (float) $obs["edgeDistance"] < 1.8 ? 1.0 : 0.0);
        if ((float) ($facts["distance"] ?? 99.0) < 5.0) $this->styleEma("tracker", (float) ($facts["aimError"] ?? 90.0) < 10.0 ? 1.0 : 0.0);
    }

    private function styleEma(string $key, float $value): void {
        $this->style[$key] += ($value - $this->style[$key]) * self::STYLE_RATE;
    }

    public function noteClickRate(float $cps): void {
        $this->style["spammer"] += (self::clamp($cps / 14.0, 0.0, 1.0) - $this->style["spammer"]) * 0.1;
    }

    public function styleLabel(): string {
        $s = $this->style;
        arsort($s);
        $top = (string) array_key_first($s);
        return $s[$top] < 0.35 ? "balanced" : $top;
    }

    private function counterBonus(string $name): float {
        $st = $this->style;
        $next = $this->predictedTendencies();
        return 1.0 + match ($name) {
            "trade", "w_tap" => $st["rusher"] * 0.8 + $next["forward"] * 0.4,
            "counter_strafe", "ad_spam" => $st["strafer"] * 0.6 + max($next["left"], $next["right"]) * 0.3,
            "chase", "sprint_in", "angle_cut", "zigzag", "pressure" => $st["camper"] * 0.7 + $next["backward"] * 0.4,
            "reach_poke", "punish_whiff" => $st["jumper"] * 0.6 + $next["jump"] * 0.5,
            "edge_push" => $st["edgeHugger"] * 0.9,
            "combo_escape", "jump_reset", "dodge" => $st["spammer"] * 0.5 + $st["tracker"] * 0.4,
            "strafe_left" => $next["right"] * 0.3,
            "strafe_right" => $next["left"] * 0.3,
            default => 0.0,
        };
    }

    private array $bandit = [];
    private int $banditPulls = 0;
    private int $exchangeGiven = 0;
    private int $exchangeTaken = 0;
    private int $exchangeEdge = 0;

    private function closeExchange(string $tactic): void {
        if (in_array($tactic, ["idle", "safe", "wall_slide"], true)) return;
        $reward = self::clamp($this->exchangeGiven - 1.2 * $this->exchangeTaken + 0.5 * $this->exchangeEdge, -5.0, 5.0);
        $b = $this->bandit[$tactic] ?? ["n" => 0, "v" => 0.0];
        $b["n"]++;
        $b["v"] += ($reward - $b["v"]) / min($b["n"], 50);
        $this->bandit[$tactic] = $b;
        $this->banditPulls++;
        $this->exchangeGiven = 0;
        $this->exchangeTaken = 0;
        $this->exchangeEdge = 0;
    }

    private function banditFactor(string $name): float {
        $b = $this->bandit[$name] ?? null;
        if ($b === null || $b["n"] === 0) return 1.05;
        $explore = sqrt(2.0 * log(max(2, $this->banditPulls)) / $b["n"]) * 0.12;
        return self::clamp(1.0 + 0.25 * tanh($b["v"]) + $explore, 0.6, 1.5);
    }

    public function noteEdgeEvent(bool $botPushedPlayerTowardsEdge): void {
        $this->exchangeEdge += $botPushedPlayerTowardsEdge ? 1 : -1;
    }

    public function banditTable(): array {
        $out = [];
        foreach ($this->bandit as $name => $b) $out[$name] = ["n" => $b["n"], "v" => round($b["v"], 2)];
        uasort($out, fn(array $a, array $b) => $b["v"] <=> $a["v"]);
        return $out;
    }

    public function exportMemory(): array {
        return ["markov" => $this->markov, "style" => $this->style, "bandit" => $this->bandit, "banditPulls" => $this->banditPulls];
    }

    public function importMemory(array $data): void {
        try {
            if (isset($data["markov"]) && is_array($data["markov"])) {
                $clean = [];
                foreach ($data["markov"] as $from => $row) {
                    if (!is_numeric($from) || !is_array($row) || (int) $from < 0 || (int) $from >= self::KEY_STATES) continue;
                    foreach ($row as $to => $count) {
                        if (!is_numeric($to) || !is_numeric($count) || (int) $to < 0 || (int) $to >= self::KEY_STATES) continue;
                        $c = (float) $count;
                        if (is_finite($c) && $c > 0.0) $clean[(int) $from][(int) $to] = min($c, 1.0e6);
                    }
                }
                $this->markov = $clean;
            }
            if (isset($data["style"]) && is_array($data["style"])) {
                foreach ($this->style as $k => $_) {
                    if (isset($data["style"][$k]) && is_numeric($data["style"][$k])) $this->style[$k] = self::clamp((float) $data["style"][$k], 0.0, 1.0);
                }
            }
            if (isset($data["bandit"]) && is_array($data["bandit"])) {
                $this->bandit = [];
                foreach ($data["bandit"] as $name => $b) {
                    if (!in_array($name, self::TACTICS, true) || !is_array($b)) continue;
                    $n = (int) ($b["n"] ?? 0);
                    $v = (float) ($b["v"] ?? 0.0);
                    if ($n > 0 && is_finite($v)) $this->bandit[$name] = ["n" => min($n, 100000), "v" => self::clamp($v, -5.0, 5.0)];
                }
            }
            $this->banditPulls = max(0, (int) ($data["banditPulls"] ?? array_sum(array_column($this->bandit, "n"))));
        } catch (\Throwable $e) {
            $this->fail("importMemory", $e);
        }
    }

    public function forget(): void {
        $this->learned = self::defaultLearned();
        $this->markov = [];
        $this->bandit = [];
        $this->banditPulls = 0;
        $this->style = ["rusher" => 0.3, "strafer" => 0.3, "camper" => 0.3, "jumper" => 0.2, "edgeHugger" => 0.2, "spammer" => 0.3, "tracker" => 0.4];
        if ($this->training) $this->profile = $this->trainedProfile();
    }

    private function resetTelemetry(): void {
        $this->telemetry = [
            "thinks" => 0, "inReach" => 0, "clicks" => 0, "attacks" => 0, "aimMisses" => 0, "hitsLanded" => 0, "hitsTaken" => 0,
            "autojumps" => 0, "sprintJumps" => 0, "jumps" => 0, "unsticks" => 0, "edgeSaves" => 0, "distanceSum" => 0.0, "strafeSum" => 0.0, "tactics" => [], "rejected" => [],
        ];
    }

    public function telemetry(): array {
        $t = $this->telemetry;
        $n = max(1, $t["thinks"]);
        $t["avgDistance"] = round($t["distanceSum"] / $n, 2);
        $t["avgStrafe"] = round($t["strafeSum"] / $n, 2);
        $t["inReachPct"] = round($t["inReach"] / $n * 100);
        unset($t["distanceSum"], $t["strafeSum"]);
        arsort($t["tactics"]);
        return $t;
    }

    private static function selfDefaults(): array {
        return ["x" => 0.0, "y" => 0.0, "z" => 0.0, "yaw" => 0.0, "pitch" => 0.0, "vy" => 0.0, "onGround" => true, "health" => 20.0, "maxHealth" => 20.0, "hurtTicks" => 0, "collidedH" => false];
    }

    private static function targetDefaults(): array {
        return ["x" => 0.0, "y" => 0.0, "z" => 0.0, "yaw" => 0.0, "pitch" => 0.0, "onGround" => true, "sprinting" => false, "sneaking" => false, "health" => 20.0, "maxHealth" => 20.0, "hurtTicks" => 0];
    }

    private static function sanitize(array $in, array $defaults): array {
        $out = $defaults;
        foreach ($defaults as $k => $d) {
            if (!array_key_exists($k, $in)) continue;
            $v = $in[$k];
            if (is_bool($d)) $out[$k] = (bool) $v;
            elseif (is_int($d)) $out[$k] = is_numeric($v) ? (int) $v : $d;
            else $out[$k] = (is_numeric($v) && is_finite((float) $v)) ? (float) $v : $d;
        }
        $out["yaw"] = self::wrapDegrees((float) $out["yaw"]);
        $out["pitch"] = self::clamp((float) $out["pitch"], -90.0, 90.0);
        return $out;
    }

    private static function validIntent(array $i): bool {
        foreach (["forward", "strafe", "yaw", "pitch"] as $k) {
            if (!isset($i[$k]) || !is_float($i[$k]) || !is_finite($i[$k])) return false;
        }
        return abs($i["forward"]) <= 1.0001 && abs($i["strafe"]) <= 1.0001 && abs($i["pitch"]) <= 90.0;
    }

    private function safeIntent(array $self, string $why): array {
        return [
            "forward" => 0.0, "strafe" => 0.0, "jump" => false, "sprint" => false,
            "yaw" => self::wrapDegrees((float) ($self["yaw"] ?? 0.0)), "pitch" => self::clamp((float) ($self["pitch"] ?? 0.0), -89.0, 89.0),
            "attack" => false, "swing" => false, "tactic" => "safe", "reason" => $why, "distance" => 0.0,
        ];
    }

    private function fail(string $where, \Throwable $e): void {
        $this->errors++;
        $this->lastError = $where . ": " . get_class($e) . ": " . $e->getMessage() . " @" . basename($e->getFile()) . ":" . $e->getLine();
    }

    public function errors(): int {
        return $this->errors;
    }

    public function lastError(): string {
        return $this->lastError;
    }

    public function debugLine(): string {
        $next = $this->predictNextKeys();
        $t = $this->telemetry();
        return sprintf("%s | %s | %s | hits %d/%d clicks | reach %d%% | style %s | next %s (%d%%)", self::LEVEL_NAMES[$this->activeLevel()] ?? "?", $this->tactic, $this->reason,
            $t["hitsLanded"], $t["clicks"], $t["inReachPct"], $this->styleLabel(), $next["label"], (int) round($next["prob"] * 100));
    }

    public function currentTactic(): string {
        return $this->tactic;
    }

    public static function simulate(string $mode, int $level, string $opponent = "still", int $ticks = 600, int $seed = 777, bool $training = false, float $reach = self::REACH): array {
        $m = new self($mode, $level, [], $seed);
        $m->setReach($reach);
        $reach = $m->reach();
        $m->setTraining($training);
        $m->onRoundStart(0);
        $bot = ["x" => 0.0, "y" => 64.0, "z" => 0.0, "yaw" => 0.0, "pitch" => 0.0, "onGround" => true];
        $p = ["x" => 0.0, "y" => 64.0, "z" => 5.0, "yaw" => 180.0, "pitch" => 0.0, "onGround" => true, "sprinting" => false];
        $world = ["ringX" => 0.0, "ringZ" => 2.5, "ringRadius" => 9.0, "groundAt" => fn(float $x, float $z) => self::horizontal($x, $z - 2.5) < 9.0, "pathAt" => fn(float $x, float $z) => self::PATH_CLEAR];
        $maxTurn = 0.0;
        $firstReach = -1;
        $hurtUntil = 0;
        $hits = 0;
        for ($t = 0; $t < $ticks; $t++) {
            switch ($opponent) {
                case "strafe":
                    $a = $t / 18.0;
                    $p["x"] = sin($a) * 3.0;
                    $p["z"] = 5.0 + cos($a * 0.7);
                    break;
                case "rush":
                    $dx = $bot["x"] - $p["x"];
                    $dz = $bot["z"] - $p["z"];
                    $d = max(0.001, self::horizontal($dx, $dz));
                    if ($d > 1.8) {
                        $p["x"] += $dx / $d * 0.25;
                        $p["z"] += $dz / $d * 0.25;
                    }
                    $p["sprinting"] = true;
                    break;
                case "run":
                    $p["z"] += 0.12;
                    break;
            }
            $p["yaw"] = self::yawTo($p["x"], $p["z"], $bot["x"], $bot["z"]);
            $p["hurtTicks"] = max(0, $hurtUntil - $t);
            $i = $m->think($bot, $p, $world, $t);
            $maxTurn = max($maxTurn, abs(self::wrapDegrees($i["yaw"] - $bot["yaw"])));
            $speed = $i["sprint"] ? self::SPRINT_SPEED : self::WALK_SPEED;
            [$vx, $vz] = self::inputToWorld($i["yaw"], $i["forward"], $i["strafe"]);
            $bot["x"] += $vx * $speed;
            $bot["z"] += $vz * $speed;
            $bot["yaw"] = $i["yaw"];
            $bot["pitch"] = $i["pitch"];
            $gap = self::horizontal($p["x"] - $bot["x"], $p["z"] - $bot["z"]) - self::HITBOX_HALF;
            if ($gap <= $reach && $firstReach < 0) $firstReach = $t;
            if ($i["attack"] && $t >= $hurtUntil && $gap <= $reach) {
                $hits++;
                $hurtUntil = $t + self::HURT_TIME;
                $m->onBotHitTarget($t);
            }
            if ($training) $m->observeTarget($p, $bot);
        }
        $tel = $m->telemetry();
        return [
            "hitsPerSecond" => round($hits / ($ticks / 20.0), 2),
            "firstReach" => $firstReach,
            "avgDistance" => $tel["avgDistance"],
            "avgStrafe" => $tel["avgStrafe"],
            "inReachPct" => $tel["inReachPct"],
            "maxTurn" => round($maxTurn, 1),
            "jumps" => $tel["jumps"],
            "errors" => $m->errors(),
            "lastError" => $m->lastError(),
            "topTactics" => array_slice(array_keys($tel["tactics"]), 0, 4),
        ];
    }

    public static function selfTest(int $ticks = 600): array {
        $problems = [];
        foreach (self::MODES as $mode) {
            foreach ([self::EASY, self::MEDIUM, self::HARD] as $level) {
                foreach (["still", "strafe", "rush", "run"] as $opp) {
                    $r = self::simulate($mode, $level, $opp, $ticks, 4242 + $level);
                    $tag = "$mode/" . self::LEVEL_NAMES[$level] . "/$opp";
                    if ($r["errors"] > 0) $problems[] = "$tag errors: " . $r["lastError"];
                    if ($r["maxTurn"] > 45.0) $problems[] = "$tag turned {$r["maxTurn"]}° in one tick";
                    if ($opp !== "run" && ($r["firstReach"] < 0 || $r["firstReach"] > 80)) $problems[] = "$tag reached the opponent at tick {$r["firstReach"]}";
                    if ($opp === "still" && $r["hitsPerSecond"] < 1.0) $problems[] = "$tag only {$r["hitsPerSecond"]} hits/s on a standing target";
                    if ($opp === "strafe" && $r["hitsPerSecond"] < 0.5) $problems[] = "$tag only {$r["hitsPerSecond"]} hits/s on a strafing target";
                    if ($mode === self::SUMO && $r["avgStrafe"] > 0.55) $problems[] = "$tag strafes too much (avg {$r["avgStrafe"]}), orbiting";
                    if ($mode !== self::SUMO && in_array($opp, ["still", "strafe"], true) && ($r["avgStrafe"] < 0.3 || $r["avgStrafe"] > 0.85)) $problems[] = "$tag avg strafe {$r["avgStrafe"]}: not strafe-fighting";
                    if ($mode !== self::SUMO && $level !== self::EASY && in_array($opp, ["still", "strafe"], true) && $r["jumps"] === 0) $problems[] = "$tag never jumped (no crits or jump-ins)";
                    if ($opp === "still" && $r["avgDistance"] > 2.6) $problems[] = "$tag keeps {$r["avgDistance"]} blocks away from a standing target, camping";
                    if ($opp === "run" && $mode !== self::SUMO && $r["avgDistance"] > 4.0) $problems[] = "$tag lets a fleeing target escape (avg {$r["avgDistance"]} blocks)";
                }
            }
            $t = self::simulate($mode, self::MEDIUM, "strafe", 300, 99, true);
            if ($t["errors"] > 0) $problems[] = "$mode training errors: " . $t["lastError"];
        }
        foreach ([2.5, 4.0] as $reach) {
            $r = self::simulate(self::CLASSIC, self::MEDIUM, "still", $ticks, 7, false, $reach);
            if ($r["hitsPerSecond"] < 1.0) $problems[] = "reach $reach: only {$r["hitsPerSecond"]} hits/s";
        }
        $bad = new self(self::SUMO, self::HARD);
        $i = $bad->think(["x" => NAN, "yaw" => INF], ["x" => "nope"], ["groundAt" => fn() => throw new \RuntimeException("probe"), "pathAt" => fn() => "weird"], 1);
        if (!self::validIntent($i)) $problems[] = "garbage input produced an invalid intent";
        $wall = new self(self::CLASSIC, self::MEDIUM, [], 5);
        $jumped = false;
        for ($t = 0; $t < 40; $t++) {
            $i = $wall->think(["x" => 0.0, "y" => 64.0, "z" => 0.0, "yaw" => 0.0, "onGround" => true], ["x" => 0.0, "y" => 64.0, "z" => 6.0], ["pathAt" => fn(float $x, float $z) => $z > 0.4 && $z < 1.6 ? self::PATH_STEP : self::PATH_CLEAR], $t);
            if ($i["jump"]) $jumped = true;
        }
        if (!$jumped) $problems[] = "autojump never jumped a one-block step";
        return $problems;
    }
}
