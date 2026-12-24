"""Supervise the private BEN API and public authenticated gateway."""
import os
import pathlib
import signal
import subprocess
import sys
import time
import gateway

root = pathlib.Path(os.environ.get("BEN_HOME", "/opt/ben"))
children = []
stopping = False


def stop(signum=None, frame=None):
    global stopping
    if stopping:
        return
    stopping = True
    for child in children:
        if child.poll() is None:
            child.terminate()
    for child in children:
        try:
            child.wait(timeout=5)
        except subprocess.TimeoutExpired:
            child.kill()


def main():
    if len(os.environ.get("BEN_API_TOKEN", "")) < 24:
        raise SystemExit("Set a private BEN_API_TOKEN before deployment")
    signal.signal(signal.SIGTERM, stop)
    signal.signal(signal.SIGINT, stop)
    engine = subprocess.Popen([sys.executable, "gameapi.py", "--host", "127.0.0.1", "--port", "8085", "--config", "config/minibridge.conf", "--allowed-hosts", "127.0.0.1,localhost", "--record", "false", "--verbose", "false"], cwd=root / "src")
    children.append(engine)
    children.append(subprocess.Popen([sys.executable, str(pathlib.Path(__file__).with_name("gateway.py"))]))
    try:
        while not stopping:
            if any(child.poll() is not None for child in children):
                raise SystemExit("BEN or gateway exited")
            time.sleep(0.5)
    finally:
        stop()


if __name__ == "__main__":
    main()
