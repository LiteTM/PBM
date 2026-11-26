![PBM+](https://kommodo.ai/i/RN6nDuf00u0bjDZTYpnZ)

# PBM+ (PocketMine Behaviour Model)

PBM+ adds practice bots to a PocketMine-MP 5 server. You can duel a bot in Sumo, Classic or Midfight, tune how hard it plays, and let it learn from the way you fight.

The plugin is in beta. It works on its own, does not depend on any other plugin, and can be removed at any time.

Made by LiteTM/Phrqndy. The PHP model weights were built by Phrqndy, Retrained using random stubs/data from my old server plugin that collected data, imported data using Opus 5.5 with Ponytail Skill. 

## Requirements

- PocketMine-MP 5 (built and tested on API 5.51 with PHP 8.4)
- Nothing else. The form library it uses is included.

## Installing

1. Copy the `PBMPlus` folder into your server's `plugins` folder. Folder plugins need DevTools; you can also build a `.phar` from it.
2. Restart the server. The console shows the PBM+ logo and a progress bar for each loading step, and ends with a "Ready" line.
3. Join and run `/pbm`. Only operators can use it by default.

If you used the older BotDuels test plugin, PBM+ copies its saved player data on first start. The old files are not changed.

## Commands

| Command | What it does |
| --- | --- |
| `/pbm` or `/bot` | Opens the menu |
| `/pbm duel [sumo\|classic\|midfight]` | Spawns the bot five blocks in front of you and starts a duel |
| `/pbm pause` | Pauses or resumes the bot |
| `/pbm delete` | Removes your bot |
| `/pbm debug` | Shows how the bot has been playing |

Permission: `pbm.command` (operators by default).

## Duels

The bot never damages you. Its hits knock you back, and in Classic and Midfight they also take from a health bar shown above your hotbar.

- **Sumo:** knock the bot off. Whoever drops two blocks below where the duel started loses.
- **Classic:** the bot has a diamond sword and iron armour. Bring its health down before it empties yours.
- **Midfight:** fists only, one damage per hit, so fights run longer.

A duel ends in a draw after three minutes, or if you walk more than 48 blocks away or change world.

## Settings

Open `/pbm` and choose **Settings**. Everything is saved per player.

| Setting | Notes |
| --- | --- |
| Name | Shown above the bot |
| Mode | Sumo, Classic or Midfight |
| Level | Easy, Medium or Hard. Hidden while Training mode is on |
| Reach | 1.5 to 6 blocks. Normal survival reach is 3 |
| Knockback | Hive Sumo, Classic Sumo or Custom |
| Custom knockback | Horizontal and vertical strength plus the delay between hits. Only used when Knockback is set to Custom |
| Sumo ring radius | 3 to 10 blocks |
| Countdown | Three seconds before the fight starts |
| Training mode | The bot learns from you and writes `TR.txt` |
| Training messages | Short `[TTR]` lines in chat while training |
| Debug info | Adds the bot's current plan to its name tag and chat |

### Knockback presets

| Preset | Horizontal | Vertical | Hit delay |
| --- | --- | --- | --- |
| Hive Sumo | 0.38 | 0.36 | 10 ticks |
| Classic Sumo | 0.40 | 0.40 | 10 ticks |
| Custom | your choice | your choice | your choice |

The same values apply both ways: to the bot's hits on you and yours on the bot. The Hive preset is our best match to how Sumo feels there; The Hive does not publish its numbers, so adjust it with Custom if it feels off.

## How the bot plays

The bot's job is to get to you and hit you. It rushes in at the start of a round and chases you if you run. It does not back off, camp or wait.

- In Sumo it walks into you and pushes, while watching the edge so it does not fall off following you.
- In Classic and Midfight it strafes left and right while hitting, holds a fighting distance of about two blocks, and jumps for critical hits. It also jumps into range so its first hit lands while falling.
- It jumps over one-block steps on its own, climbs towards you when you stand higher, sprint-jumps on long chases and slides along walls.
- It turns its head and changes direction gradually, so it does not snap or teleport.

Difficulty changes reaction time, aim, clicking and technique. Reach is set separately.

| | Easy | Medium | Hard |
| --- | --- | --- | --- |
| Reaction | 8 to 14 ticks | 5 to 9 ticks | 2 to 5 ticks |
| Fastest head turn | 10° per tick | 16° per tick | 26° per tick |
| Clicks per second | about 6.5 | about 9.5 | about 12.5 |
| W-taps and jump resets | rarely | often | nearly always |

## Training mode

With Training mode on, the bot studies you during every duel and the Level setting is ignored. Over time it picks up your preferred distance, strafing, jumping, sprinting, clicking speed, W-taps, jump resets, critical hits, reaction time and aim. It also guesses which keys you will press next, works out your play style, and keeps score of which of its own moves work best against you.

The **Training report** in the menu shows what it has learned. It also has a button to reset it.

### TR.txt

Every observation is written as one line to `plugin_data/PBMPlus/TR.txt`: server tick, time, player, event type, then `key=value` fields. Lines are written in the background every two seconds, so recording never slows the server down.

Each tick records your position and movement, speed and look direction, whether you are on the ground, sprinting, sneaking, jumping or falling, swimming, gliding or in water, lava or cobweb, the keys you are holding, your held item, armour, health, hunger and effects, and your distance and angle to the bot. In Sumo it also records your distance to the edge.

Events are logged as they happen: hits in both directions with damage, critical hits, timing, combos and knockback, item switches, item use, sprint and sneak changes, ring pushes and falls, and the start and end of each round.

With training messages on, you also get a readable summary in chat:

```
[TTR]: Player is holding W+D at 5.6 b/s, 2.4 blocks away, closing in, facing bot 0.97
```

Crawling is logged as `n/a` because PocketMine does not track it.

## Reliability

- Every part of the bot runs inside error handling. If one bot fails three times, it is removed and its owner is told; the server keeps running.
- Bots never save into the world, ignore damage from anyone but their owner, and cannot die. A finishing hit ends the duel instead.
- Bots are removed when their owner leaves, deletes them or when the plugin shuts down.
- On every start the plugin simulates 36 fights to check the model before anyone plays against it.

## Files

```
PBMPlus/
  plugin.yml
  README.md
  src/pbm/
    PBM.php                    plugin start-up, commands and events
    model.php                  how the bot decides what to do
    bot/PbmBot.php             the bot itself: movement, jumping, swinging
    duel/DuelSession.php       one player's bot, settings and duel
    ui/PbmForms.php            menus
    training/
      TrainingRecorder.php     TR.txt lines and chat summaries
      AsyncAppendTask.php      background file writing
  src/dktapps/pmforms/         bundled form library
```

Saved data: `plugin_data/PBMPlus/players/<name>.json` holds each player's settings and what the bot learned. Training output goes to `plugin_data/PBMPlus/TR.txt`.

## Testing without a server

The decision code does not need a running server:

```php
require "src/pbm/model.php";
print_r(pbm\model::simulate("classic", pbm\model::HARD, "strafe"));
print_r(pbm\model::selfTest());
```

`simulate()` pits the bot against a scripted opponent (`still`, `strafe`, `rush` or `run`) and reports hits per second, how quickly it reached the opponent, average distance and sideways movement, and how many times it jumped. `selfTest()` returns an empty list when everything passes.

## Known limits

- The bot steers around walls and jumps single blocks but does not find its way through mazes or large builds.
- `TR.txt` is not rotated. A training duel adds about 20 lines per second.
