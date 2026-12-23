"""Live BEN check. Keep BEN_API_TOKEN in the environment, never a command argument."""
import argparse
import json
import os
import time
import urllib.parse
import urllib.request
from gateway import SEATS, SUITS, hand_cards, trick_winner

DEAL = ["862.62.AQT52.A96", "AQJT9.Q875.97.K7", "7543.AT943.8.JT8", "K.KJ.KJ643.Q5432"]


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("url", help="HTTPS service origin, without /solve")
    parser.add_argument("--full", action="store_true", help="Play all 52 cards to verify history replay")
    args = parser.parse_args()
    url = args.url.rstrip("/")
    parsed = urllib.parse.urlparse(url)
    if parsed.scheme != "https" or parsed.username or parsed.password:
        raise SystemExit("Use an HTTPS service origin")
    token = os.environ.get("BEN_API_TOKEN", "")
    if len(token) < 24:
        raise SystemExit("Set BEN_API_TOKEN in the environment")
    class NoRedirect(urllib.request.HTTPRedirectHandler):
        def redirect_request(self, *args):
            return None
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    with opener.open(url + "/health", timeout=15) as response:
        if json.load(response).get("ready") is not True:
            raise SystemExit("BEN is not ready")
    original = {seat: hand for seat, hand in zip(SEATS, DEAL)}
    remaining = {seat: hand_cards(hand) for seat, hand in original.items()}
    turn = "E"; played = []; trick = []; durations = []
    for index in range(52 if args.full else 3):
        controller = "N" if turn == "S" else turn
        legal = [card for card in remaining[turn] if trick and card[0] == trick[0][1][0]] or remaining[turn][:]
        payload = dict(action="lead" if index == 0 else "play", hand=original[controller], seat=controller, turn=turn, declarer="N", contract="3N", dealer="N", vul="none", ctx="3N------", played="".join(played), legal_cards=legal, minibridge=True)
        if index:
            payload["dummy"] = original["S"]
        request = urllib.request.Request(url + "/solve", data=json.dumps(payload).encode(), headers={"Authorization": "Bearer " + token, "Content-Type": "application/json"})
        started = time.monotonic()
        try:
            with opener.open(request, timeout=10) as response:
                result = json.load(response)
        except Exception:
            raise SystemExit(f"Live BEN request failed at card {index + 1}") from None
        durations.append(time.monotonic() - started)
        card = result.get("card")
        if result.get("engine") != "ben" or card not in legal:
            raise SystemExit(f"BEN returned an invalid play at card {index + 1}")
        remaining[turn].remove(card); played.append(card); trick.append((turn, card))
        turn = SEATS[(SEATS.index(turn) + 1) % 4]
        if len(trick) == 4:
            turn = trick_winner(trick, "N"); trick = []
    print(json.dumps({"engine": "ben", "legal_plays": len(played), "max_seconds_per_card": round(max(durations), 2), "mean_seconds_per_card": round(sum(durations) / len(durations), 2)}))


if __name__ == "__main__":
    main()
