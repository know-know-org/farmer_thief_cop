# Monte Carlo simulation of the Farmer / Thief / Policeman game

`simulation.py` plays the game described in `farmer_thief_policeman.md` many times with players who pick their cards at random (no intelligence), and reports which moves are the most promising.

It needs Python 3.10 or newer and no additional packages.

```
python3 simulation.py
python3 simulation.py --help
```

A default run (4 players, 20 rounds, 20,000 games) takes about 7 seconds.


# 1. What the script reports

The script prints two analyses.

**1. All players random.**

- The average points per player per round.
- How often a round ends with no thief, with the thief caught, or with the thief succeeding.
- For each card: how often it was played, how many points it earned per play, and how often the winners played it. If winners played a card more often than everybody did on average, that card helps winning.

**2. One player always plays the same card, the others play randomly.**

- The points per round of that player.
- The points per round of the other players.
- The probability that this player wins the game.
- A ranking of the moves by the chosen goal (points or winning).

The row "random" in the second table is the comparison: a player who behaves like everybody else.


# 2. Options

| Option | Meaning | Default |
|---|---|---|
| `-p`, `--players` | Number of players | 4 |
| `-r`, `--rounds` | Rounds per game | 20 |
| `-g`, `--games` | Number of simulated games | 20000 |
| `--farmer-points` | Points a farmer produces per round | 10 |
| `--weights FARMER THIEF POLICE` | How likely random players are to pick each card | 1 1 1 |
| `--cards-per-type N` | Each player holds N cards of every type and each card can be played only once | 0 (cards are never used up) |
| `--seed` | Random seed, for reproducible runs | none |

Game variants:

| Variant in the rules | Option |
|---|---|
| 1. Goal is winning | `--goal win` ranks the moves by win probability instead of points |
| 2. Accumulated wealth | `--accumulated-wealth` |
| 3. Absence of police | `--no-police` |
| 4. Anonymous roles | no option (see below) |
| 5. Communication and negotiation | no option (see below) |

Variants 4 and 5 only change what the players know about each other. Random players ignore that information, so the simulation gives the same numbers as in the base game.

The options can be combined, for example:

```
python3 simulation.py --players 5 --rounds 30 --goal win --accumulated-wealth
python3 simulation.py --weights 6 1 1
```

The second example simulates mostly honest opponents: they farm in 75% of the rounds.


# 3. Results

All runs use 4 players and 20 rounds. The opponents pick each card equally often, except in the last row.

Points per round of a player who always plays the same card:

| Setting | Always farmer | Always thief | Always policeman |
|---|---|---|---|
| Base game (20,000 games) | 5.18 | 2.55 | 2.11 |
| Accumulated wealth (5,000 games) | 0.97 | 6.25 | 2.11 |
| No police (5,000 games) | 1.26 | 8.61 | – |
| 5 players, mostly farmers, `--weights 6 1 1` (3,000 games) | 6.58 | 16.28 | 4.29 |

Win probability of the same player:

| Setting | Always farmer | Always thief | Always policeman | By pure chance |
|---|---|---|---|---|
| Base game | 25% | 37% | 14% | 25% |
| Accumulated wealth | 1% | 79% | 14% | 25% |
| No police | 0% | 100% | – | 25% |
| 5 players, mostly farmers | 0% | 100% | 7% | 20% |

What this shows:

- **Base game.** Farming earns the most points, but the thief wins most often. The best move therefore depends on the goal: "live as well as possible" favours the farmer, "goal is winning" favours the thief.
- **Policeman.** In every setting with police, the policeman is the weakest card for the player who plays it. The others benefit from it: policing is a service to the group that costs the one who provides it.
- **Accumulated wealth.** Stealing becomes far more attractive and farming almost worthless, because a farmer can lose everything in a single round.
- **No police.** The thief always wins. A player who only farms never does.
- **Honest opponents.** The more the others farm, the better stealing pays.

In the base game with all players random, the average is 3.28 points per player per round. If everybody farmed, it would be 10.


# 4. Assumptions

The rules leave some details open. The simulation assumes the following.

- **Rounding.** Shared points are rounded down and the remainder is lost.
- **Winning.** A tie counts as a shared win.
- **No farmers on the table.** Nobody gets any points.
- **Accumulated wealth.** Thieves take the full wealth of the players who played farmer in that round, and nobody else's. Policemen still take only half of the points produced in that round. With `--police-takes-wealth` they take half of the farmers' accumulated wealth too.
- **Cards.** By default cards are never used up, so every player can play any card in every round. With `--cards-per-type N` each card can be played only once. "Always plays X" then means "plays X until it runs out", and the second table says more about timing than about the card.


# 5. Limits

- The players do not learn or react. The results show how a move performs against random opponents, not against people who adapt.
- All numbers are estimates and vary slightly from run to run. More games (`--games`) give more stable numbers.
