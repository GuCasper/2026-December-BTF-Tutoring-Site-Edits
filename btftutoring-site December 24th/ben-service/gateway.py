"""Authenticated MiniBridge gateway to BEN's localhost REST API. Standard library only."""
import hmac
import json
import os
import re
import threading
import urllib.error
import urllib.parse
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

SEATS = "NESW"
SUITS = "SHDC"
RANKS = "23456789TJQKA"
MAX_BODY = 8192
BEN_BASE = "http://127.0.0.1:8085"


class GatewayError(Exception):
    def __init__(self, message, status=400):
        super().__init__(message)
        self.status = status


def hand_cards(value):
    if not isinstance(value, str) or not re.fullmatch(r"[AKQJT2-9]*\.[AKQJT2-9]*\.[AKQJT2-9]*\.[AKQJT2-9]*", value):
        raise GatewayError("Invalid PBN hand")
    cards = [suit + rank for suit, group in zip(SUITS, value.split(".")) for rank in group]
    if len(cards) != 13 or len(set(cards)) != 13:
        raise GatewayError("Expected 13 distinct original cards")
    return cards


def trick_winner(trick, trump):
    leader = trick[0][1][0]
    def score(play):
        suit, rank = play[1]
        return (2 if suit == trump else 1 if suit == leader else 0, RANKS.index(rank))
    return max(trick, key=score)[0]


def validate_request(data):
    allowed = {"action", "hand", "dummy", "seat", "turn", "declarer", "contract", "dealer", "vul", "ctx", "played", "legal_cards", "minibridge"}
    if not isinstance(data, dict) or set(data) - allowed or data.get("minibridge") is not True:
        raise GatewayError("Expected a MiniBridge observation")
    if data.get("action") not in ("lead", "play"):
        raise GatewayError("Invalid action")
    for key in ("seat", "turn", "declarer", "dealer"):
        if not isinstance(data.get(key), str) or len(data[key]) != 1 or data[key] not in SEATS:
            raise GatewayError("Invalid seat")
    contract = data.get("contract")
    if not isinstance(contract, str) or not re.fullmatch(r"[1-7][SHDCN]", contract):
        raise GatewayError("Invalid contract")
    if data.get("vul") not in ("none", "NS", "EW", "both"):
        raise GatewayError("Invalid vulnerability")
    offset = (SEATS.index(data["declarer"]) - SEATS.index(data["dealer"])) % 4
    ctx = "--" * offset + contract + "------"
    if data.get("ctx") != ctx:
        raise GatewayError("Contract context does not match declarer")
    hand = hand_cards(data.get("hand"))
    played = data.get("played")
    if not isinstance(played, str) or not re.fullmatch(r"(?:[SHDC][AKQJT2-9])*", played) or len(played) > 102:
        raise GatewayError("Invalid play history")
    history = [played[i:i + 2] for i in range(0, len(played), 2)]
    if len(set(history)) != len(history):
        raise GatewayError("Repeated card in play history")
    turn = SEATS[(SEATS.index(data["declarer"]) + 1) % 4]
    trick = []
    for card in history:
        trick.append((turn, card))
        turn = SEATS[(SEATS.index(turn) + 1) % 4]
        if len(trick) == 4:
            turn = trick_winner(trick, contract[1])
            trick = []
    if data["turn"] != turn:
        raise GatewayError("Turn does not match play history")
    dummy_seat = SEATS[(SEATS.index(data["declarer"]) + 2) % 4]
    controller = data["declarer"] if turn == dummy_seat else turn
    if data["seat"] != controller:
        raise GatewayError("Incorrect robot controller")
    opening = data["action"] == "lead"
    if opening:
        if history or "dummy" in data:
            raise GatewayError("Dummy must remain hidden before the opening lead")
        playing_hand = hand
    else:
        if not history:
            raise GatewayError("Play requires an opening lead")
        dummy = hand_cards(data.get("dummy"))
        if set(hand) & set(dummy):
            raise GatewayError("Hand and dummy overlap")
        playing_hand = dummy if turn == dummy_seat else hand
    remaining = [card for card in playing_hand if card not in history]
    follow = [card for card in remaining if trick and card[0] == trick[0][1][0]]
    legal = follow or remaining
    supplied = data.get("legal_cards")
    if not legal or not isinstance(supplied, list) or not all(isinstance(card, str) for card in supplied) or len(supplied) != len(set(supplied)) or set(supplied) != set(legal):
        raise GatewayError("Legal cards do not match the visible hand and history")
    params = {key: data[key] for key in ("hand", "seat", "dealer", "vul", "ctx", "played")}
    if not opening:
        params["dummy"] = data["dummy"]
    params.update(tournament="mp", details="false", format="false")
    return data["action"], params, legal


def upstream_get(path, params=None, timeout=4.2, base=BEN_BASE):
    url = base + path + ("?" + urllib.parse.urlencode(params) if params else "")
    # BEN stays on localhost; no user-controlled URL or redirected requests.
    class NoRedirect(urllib.request.HTTPRedirectHandler):
        def redirect_request(self, req, fp, code, msg, headers, newurl):
            return None
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    with opener.open(url, timeout=timeout) as response:
        raw = response.read(262145)
        if len(raw) > 262144:
            raise GatewayError("Invalid BEN response", 502)
        return json.loads(raw)


def solve(data, fetch=upstream_get):
    action, params, legal = validate_request(data)
    try:
        result = fetch("/" + action, params)
    except (OSError, ValueError, urllib.error.URLError):
        raise GatewayError("BEN is unavailable", 503) from None
    card = result.get("card") if isinstance(result, dict) else None
    if card not in legal:
        raise GatewayError("BEN did not return a legal card", 502)
    return {"engine": "ben", "profile": "minibridge-intermediate", "card": card}


def make_handler(token, fetch=upstream_get, ready=None):
    gate = threading.BoundedSemaphore(1)
    class Handler(BaseHTTPRequestHandler):
        def reply(self, status, data):
            raw = json.dumps(data).encode()
            self.send_response(status)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(raw)))
            self.send_header("Cache-Control", "no-store")
            self.end_headers()
            self.wfile.write(raw)

        def do_GET(self):
            if self.path != "/health":
                return self.reply(404, {"error": "Not found"})
            if not token:
                return self.reply(503, {"ready": False, "engine": "ben"})
            try:
                state = ready() if ready else fetch("/")
                ok = isinstance(state, dict) and bool(state.get("name"))
            except Exception:
                ok = False
            self.reply(200 if ok else 503, {"ready": ok, "engine": "ben", "profile": "minibridge-intermediate"})

        def do_POST(self):
            self.connection.settimeout(6)
            if self.path != "/solve":
                return self.reply(404, {"error": "Not found"})
            if not token or not hmac.compare_digest(self.headers.get("Authorization", "").encode(), ("Bearer " + token).encode()):
                return self.reply(401, {"error": "Unauthorized"})
            if not gate.acquire(blocking=False):
                return self.reply(503, {"error": "BEN is busy"})
            try:
                length = int(self.headers.get("Content-Length", "0"))
                if length < 1 or length > MAX_BODY:
                    raise GatewayError("Invalid request size", 413)
                data = json.loads(self.rfile.read(length))
                self.reply(200, solve(data, fetch))
            except GatewayError as error:
                self.reply(error.status, {"error": str(error)})
            except (ValueError, OSError):
                self.reply(400, {"error": "Invalid request"})
            except Exception:
                self.reply(502, {"error": "BEN request failed"})
            finally:
                gate.release()

        def log_message(self, format, *args):
            # Never log request bodies, auth headers or hand-bearing query strings.
            pass
    return Handler


def serve():
    token = os.environ.get("BEN_API_TOKEN", "")
    if len(token) < 24:
        raise SystemExit("BEN_API_TOKEN must contain at least 24 characters")
    server = ThreadingHTTPServer(("0.0.0.0", int(os.environ.get("PORT", "10000"))), make_handler(token))
    server.serve_forever()


if __name__ == "__main__":
    serve()
