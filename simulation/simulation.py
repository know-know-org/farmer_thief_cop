#!/usr/bin/env python3
"""Monte Carlo simulation of the Farmer / Thief / Policeman game.

Rules: see farmer_thief_policeman.md. All players pick their cards at random
(no intelligence). Two analyses are printed:

  1. All players random: what does each card earn on average, and which
     cards did the winners play more often than everybody else?
  2. One "focal" player always plays the same card against random opponents:
     how many points does that earn, and how often does it win?

Examples:
  python3 simulation.py
  python3 simulation.py --players 5 --rounds 30 --games 50000
  python3 simulation.py --goal win                  # variant 1
  python3 simulation.py --accumulated-wealth        # variant 2
  python3 simulation.py --no-police                 # variant 3
  python3 simulation.py --weights 6 1 1             # mostly honest opponents

Variants 4 (anonymous roles) and 5 (communication) only change what players
*know*. Random players ignore information, so these variants give the same
numbers as the base game and have no option here.
"""

import argparse
import random
from dataclasses import dataclass

FARMER, THIEF, POLICE = "farmer", "thief", "policeman"
CARDS = (FARMER, THIEF, POLICE)


@dataclass
class Config:
    players: int = 4
    rounds: int = 20
    games: int = 20000
    farmer_points: int = 10
    weights: tuple = (1.0, 1.0, 1.0)  # farmer, thief, policeman
    cards_per_type: int = 0           # 0 = cards are never used up
    goal: str = "points"              # "points" (base game) or "win" (variant 1)
    accumulated_wealth: bool = False  # variant 2
    police_takes_wealth: bool = False  # variant 2 detail, see --help
    no_police: bool = False           # variant 3
    seed: int | None = None

    @property
    def cards(self):
        return (FARMER, THIEF) if self.no_police else CARDS

    @property
    def card_weights(self):
        return {c: w for c, w in zip(CARDS, self.weights) if c in self.cards}


def score_round(played, wealth, cfg):
    """Return the change in points of every player for one round."""
    farmers = [i for i, c in enumerate(played) if c == FARMER]
    thieves = [i for i, c in enumerate(played) if c == THIEF]
    police = [i for i, c in enumerate(played) if c == POLICE]
    gains = [0] * len(played)

    if not thieves:
        for i in farmers:
            gains[i] = cfg.farmer_points
        return gains

    # Thieves are present. Without police they take everything that is at
    # stake, with police the policemen take half of it and the thieves nothing.
    takers = police or thieves
    wealth_at_stake = cfg.accumulated_wealth and (not police or cfg.police_takes_wealth)
    pool = 0
    for i in farmers:
        stake = cfg.farmer_points + (wealth[i] if wealth_at_stake else 0)
        taken = stake // 2 if police else stake
        gains[i] = cfg.farmer_points - taken
        pool += taken
    share = pool // len(takers)  # only integer points are distributed
    for i in takers:
        gains[i] = share
    return gains


def choose_card(rng, cfg, hand, preferred=None):
    """Pick a card at random; `preferred` is played whenever it is available."""
    if hand is None:
        if preferred:
            return preferred
        weights = cfg.card_weights
    else:
        if preferred and hand[preferred] > 0:
            card = preferred
        else:
            weights = {c: w * hand[c] for c, w in cfg.card_weights.items()}
            card = None
        if card is None:
            if not any(weights.values()):  # only zero-weight cards are left
                weights = dict(hand)
            card = rng.choices(list(weights), list(weights.values()))[0]
        hand[card] -= 1
        return card
    return rng.choices(list(weights), list(weights.values()))[0]


def simulate(cfg, rng, focal_card=None):
    """Play cfg.games games. Player 0 always plays `focal_card` if it is given.

    Returns a dict of raw statistics.
    """
    n = cfg.players
    stats = {
        "plays": dict.fromkeys(cfg.cards, 0),
        "gain": dict.fromkeys(cfg.cards, 0),
        "winner_plays": dict.fromkeys(cfg.cards, 0.0),
        "outcomes": {"no thief": 0, "thief caught": 0, "thief succeeds": 0},
        "score": [0] * n,
        "wins": [0.0] * n,
    }
    plays, gain, outcomes = stats["plays"], stats["gain"], stats["outcomes"]

    for _ in range(cfg.games):
        wealth = [0] * n
        counts = [dict.fromkeys(cfg.cards, 0) for _ in range(n)]
        hands = None
        if cfg.cards_per_type:
            hands = [dict.fromkeys(cfg.cards, cfg.cards_per_type) for _ in range(n)]

        for _ in range(cfg.rounds):
            played = [
                choose_card(rng, cfg, hands[i] if hands else None,
                            focal_card if i == 0 else None)
                for i in range(n)
            ]
            gains = score_round(played, wealth, cfg)
            for i, card in enumerate(played):
                wealth[i] += gains[i]
                counts[i][card] += 1
                plays[card] += 1
                gain[card] += gains[i]
            if THIEF not in played:
                outcomes["no thief"] += 1
            elif POLICE in played:
                outcomes["thief caught"] += 1
            else:
                outcomes["thief succeeds"] += 1

        best = max(wealth)
        winners = [i for i in range(n) if wealth[i] == best]
        for i in range(n):
            stats["score"][i] += wealth[i]
        for i in winners:  # a tie is a shared win
            stats["wins"][i] += 1 / len(winners)
            for card in cfg.cards:
                stats["winner_plays"][card] += counts[i][card] / len(winners)
    return stats


def report_random(cfg, stats):
    total_plays = sum(stats["plays"].values())
    total_rounds = cfg.games * cfg.rounds
    winner_total = sum(stats["winner_plays"].values())

    print("\n1. ALL PLAYERS RANDOM")
    print(f"   Average points per player per round: "
          f"{sum(stats['score']) / total_plays:.2f} "
          f"(everybody farming would give {cfg.farmer_points})")
    print("\n   Rounds:  " + ",  ".join(
        f"{name} {count / total_rounds:.1%}" for name, count in stats["outcomes"].items()))

    print(f"\n   {'card':<10} {'played':>8} {'points per play':>16} {'played by winners':>18}")
    for card in cfg.cards:
        p = stats["plays"][card]
        per_play = stats["gain"][card] / p if p else float("nan")
        print(f"   {card:<10} {p / total_plays:>8.1%} {per_play:>16.2f} "
              f"{stats['winner_plays'][card] / winner_total:>18.1%}")
    print("   ('played by winners' above 'played' = winners used this card more than average)")


def report_focal(cfg, rng):
    n, per_player = cfg.players, cfg.games * cfg.rounds
    print("\n2. ONE PLAYER ALWAYS PLAYS THE SAME CARD (the others play randomly)")
    if cfg.cards_per_type:
        print("   (cards are limited: the card is played as long as it is in the hand)")
    print(f"\n   {'always plays':<13} {'points/round':>13} {'others points/round':>20} "
          f"{'win probability':>16}")
    results = {}
    for card in (None,) + cfg.cards:
        stats = simulate(cfg, rng, card)
        own = stats["score"][0] / per_player
        others = sum(stats["score"][1:]) / (per_player * (n - 1))
        win = stats["wins"][0] / cfg.games
        results[card or "random"] = (own, win)
        print(f"   {card or 'random':<13} {own:>13.2f} {others:>20.2f} {win:>16.1%}")
    print(f"   (win probability by pure chance: {1 / n:.1%}; ties count as shared wins)")

    index, label = (1, "win probability") if cfg.goal == "win" else (0, "points per round")
    ranking = sorted(results, key=lambda c: results[c][index], reverse=True)
    print(f"\n   Goal '{cfg.goal}' -> ranking by {label}: " + " > ".join(ranking))


def parse_args():
    parser = argparse.ArgumentParser(
        description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("-p", "--players", type=int, default=4, help="number of players (default 4)")
    parser.add_argument("-r", "--rounds", type=int, default=20, help="rounds per game (default 20)")
    parser.add_argument("-g", "--games", type=int, default=20000,
                        help="number of simulated games (default 20000)")
    parser.add_argument("--farmer-points", type=int, default=10,
                        help="points a farmer produces per round (default 10)")
    parser.add_argument("--weights", type=float, nargs=3, default=(1, 1, 1),
                        metavar=("FARMER", "THIEF", "POLICE"),
                        help="how likely random players are to pick each card (default 1 1 1)")
    parser.add_argument("--cards-per-type", type=int, default=0, metavar="N",
                        help="each player holds N cards of every type and each card can be "
                             "played only once (default 0 = cards are never used up)")
    parser.add_argument("--seed", type=int, default=None, help="random seed for reproducible runs")

    variants = parser.add_argument_group("game variants")
    variants.add_argument("--goal", choices=("points", "win"), default="points",
                          help="variant 1: rank the moves by average points (base game) "
                               "or by the probability of winning")
    variants.add_argument("--accumulated-wealth", action="store_true",
                          help="variant 2: thieves steal everything the farmers of this "
                               "round have accumulated so far, not just this round's points")
    variants.add_argument("--police-takes-wealth", action="store_true",
                          help="with --accumulated-wealth: policemen take half of the farmers' "
                               "accumulated wealth too (default: only half of this round's points)")
    variants.add_argument("--no-police", action="store_true",
                          help="variant 3: the policeman card cannot be played")
    args = parser.parse_args()

    if args.players < 2:
        parser.error("at least 2 players are needed")
    if min(args.rounds, args.games, args.farmer_points) < 1:
        parser.error("--rounds, --games and --farmer-points must be at least 1")
    if min(args.weights) < 0 or args.cards_per_type < 0:
        parser.error("--weights and --cards-per-type must not be negative")
    if args.police_takes_wealth and not args.accumulated_wealth:
        parser.error("--police-takes-wealth needs --accumulated-wealth")
    args.weights = tuple(args.weights)
    cfg = Config(**vars(args))
    if not sum(cfg.card_weights.values()):
        parser.error("at least one playable card needs a weight above 0")
    return cfg


def main():
    cfg = parse_args()
    if cfg.cards_per_type:
        max_rounds = cfg.cards_per_type * len(cfg.cards)
        if cfg.rounds > max_rounds:
            print(f"Note: only {max_rounds} cards per hand, playing {max_rounds} rounds "
                  f"instead of {cfg.rounds}.")
            cfg.rounds = max_rounds
    rng = random.Random(cfg.seed)

    variants = [name for name, on in (
        ("goal is winning", cfg.goal == "win"),
        ("accumulated wealth", cfg.accumulated_wealth),
        ("police takes wealth", cfg.police_takes_wealth),
        ("no police", cfg.no_police)) if on]
    print("FARMER / THIEF / POLICEMAN - Monte Carlo simulation")
    print(f"   {cfg.players} players, {cfg.rounds} rounds per game, {cfg.games} games")
    print("   variants: " + (", ".join(variants) or "none (base game)"))
    total = sum(cfg.card_weights.values())
    print("   random players pick: " + ", ".join(
        f"{c} {w / total:.0%}" for c, w in cfg.card_weights.items())
        + (f"  ({cfg.cards_per_type} cards per type, used up when played)"
           if cfg.cards_per_type else ""))

    report_random(cfg, simulate(cfg, rng))
    report_focal(cfg, rng)


if __name__ == "__main__":
    main()
