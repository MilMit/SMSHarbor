import hmac
import hashlib
import json
import os
import subprocess
import time
import sys

sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "..", "sdk", "python"))
from smsharbor import SMSHarborClient


def test_state_machine_invariants():
    with open("protocol/state_machine.json", "r", encoding="utf-8") as f:
        sm = json.load(f)
    assert set(sm["terminal_states"]) == {"DELIVERED", "EXPIRED", "CANCELLED"}
    for term in sm["terminal_states"]:
        assert sm["transitions"][term] == {}
    assert "UNKNOWN" in sm["rules"]["auto_retry_forbidden_from"]
    assert "PARTIALLY_SENT" in sm["rules"]["auto_retry_forbidden_from"]


def test_python_sdk_webhook_verification():
    secret = "whsec_test_123456"
    ts = str(int(time.time()))
    body = b'{"event":"sms.delivered","message_id":"msg_1"}'
    sig = hmac.new(secret.encode(), ts.encode() + b"." + body, hashlib.sha256).hexdigest()
    assert SMSHarborClient.verify_webhook(ts, body, sig, secret) is True
    assert SMSHarborClient.verify_webhook(ts, b"tampered", sig, secret) is False
    assert SMSHarborClient.verify_webhook("1000000", body, sig, secret) is False


def test_cli_doctor():
    out = subprocess.check_output([sys.executable, "cli/smsharbor", "doctor"], text=True)
    data = json.loads(out)
    assert data["cli"] == "ok"
