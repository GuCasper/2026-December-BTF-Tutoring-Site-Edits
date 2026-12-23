import configparser
import importlib.util
import json
import pathlib
import tempfile
import threading
import unittest
import urllib.error
import urllib.request
from http.server import ThreadingHTTPServer

ROOT = pathlib.Path(__file__).resolve().parents[1]
def module(name):
    spec = importlib.util.spec_from_file_location(name, ROOT / "ben-service" / (name + ".py"))
    result = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(result)
    return result

gateway = module("gateway")
prepare = module("prepare")
TOKEN = "test-only-token-for-local-qa-12345"

def observation(dummy=False):
    data = dict(action="lead", hand=".AKQJT98765432..", seat="E", turn="E", declarer="N", contract="3N", dealer="W", vul="none", ctx="--3N------", played="", legal_cards=["H" + rank for rank in "AKQJT98765432"], minibridge=True)
    if dummy:
        data.update(action="play", hand="AKQJT98765432...", seat="N", turn="S", dummy="..AKQJT98765432.", played="H2", legal_cards=["D" + rank for rank in "AKQJT98765432"])
    return data

class AdapterTests(unittest.TestCase):
    def test_opening_and_dummy(self):
        calls = []
        def fetch(path, params):
            calls.append((path, params))
            return {"card": "H2" if path == "/lead" else "D2"}
        self.assertEqual(gateway.solve(observation(), fetch)["card"], "H2")
        self.assertNotIn("dummy", calls[0][1])
        self.assertEqual(gateway.solve(observation(True), fetch)["card"], "D2")
        self.assertEqual(calls[1][1]["seat"], "N")
        self.assertEqual(calls[1][1]["played"], "H2")
        self.assertEqual(calls[1][1]["tournament"], "mp")

    def test_invalid_observations_and_engine_reply(self):
        for key, value in [("hand", "..."), ("turn", "W"), ("seat", None), ("ctx", "3N------"), ("played", "H2H2"), ("hands", {}), ("dummy", "..AKQJT98765432."), ("legal_cards", ["SA"])]:
            data = observation(); data[key] = value
            with self.subTest(key=key), self.assertRaises(gateway.GatewayError):
                gateway.validate_request(data)
        with self.assertRaises(gateway.GatewayError):
            gateway.solve(observation(), lambda *args: {"card": "SA"})

    def test_profile_and_minibridge_sampling_patch(self):
        with tempfile.TemporaryDirectory(prefix="ben-qa-", dir=ROOT / "tests") as folder:
            self.assertEqual(pathlib.Path(folder).resolve().parent, (ROOT / "tests").resolve())
            root = pathlib.Path(folder); (root / "src/config").mkdir(parents=True)
            base = ROOT / ".tools/ben-reference"
            config_text = (base / "default_api.conf").read_text() if (base / "default_api.conf").exists() else "[models]\nname = BEN\n[cardplay]\ndecl_nt = models/TF2models/example.keras\n"
            (root / "src/config/default_api.conf").write_text(config_text, encoding="utf-8")
            original = (base / "sample.py").read_text(encoding="utf-8") if (base / "sample.py").exists() else "import numpy as np\nclass Sampler:\n    def get_bid_scores(self, nesw_i, partner, auction, vuln, sample_hands, models):\n        return sample_hands\n"
            (root / "src/sample.py").write_text(original, encoding="utf-8")
            destination = prepare.prepare(root)
            config = configparser.ConfigParser(interpolation=None); config.read(destination)
            self.assertEqual(config.getint("cardplay", "sample_hands_play"), 12)
            self.assertFalse(config.getboolean("cardplay", "use_biddinginfo"))
            self.assertFalse(config.getboolean("pimc", "pimc_use_declaring"))
            self.assertFalse(config.getboolean("models", "use_bba_to_count_aces"))
            self.assertIn("models/TF2models/", config.get("cardplay", "decl_nt"))
            patched = (root / "src/sample.py").read_text()
            self.assertIn("if not self.use_biddinginfo:\n            return np.ones(sample_hands.shape[0]", patched)
            compile(patched, "sample.py", "exec")

class HttpTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.calls = []
        def fetch(path, params=None):
            cls.calls.append(path)
            return {"card": "H2" if path == "/lead" else "D2"}
        cls.server = ThreadingHTTPServer(("127.0.0.1", 0), gateway.make_handler(TOKEN, fetch, ready=lambda: {"name": "BEN"}))
        cls.thread = threading.Thread(target=cls.server.serve_forever, daemon=True); cls.thread.start()
        cls.url = "http://127.0.0.1:" + str(cls.server.server_port)

    @classmethod
    def tearDownClass(cls):
        cls.server.shutdown(); cls.server.server_close(); cls.thread.join()

    def test_health(self):
        with urllib.request.urlopen(self.url + "/health") as response:
            self.assertTrue(json.load(response)["ready"])

    def test_auth_and_card(self):
        body = json.dumps(observation()).encode()
        request = urllib.request.Request(self.url + "/solve", data=body, headers={"Content-Type": "application/json"})
        before = len(self.calls)
        with self.assertRaises(urllib.error.HTTPError) as failure:
            urllib.request.urlopen(request)
        self.assertEqual(failure.exception.code, 401)
        self.assertEqual(len(self.calls), before)
        request.add_header("Authorization", "Bearer " + TOKEN)
        with urllib.request.urlopen(request) as response:
            self.assertEqual(json.load(response), {"engine": "ben", "profile": "minibridge-intermediate", "card": "H2"})

if __name__ == "__main__":
    unittest.main()
