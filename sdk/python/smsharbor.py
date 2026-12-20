import hashlib
import hmac
import json
import time
import urllib.error
import urllib.request
from typing import Any, Dict, Optional


class SMSHarborError(Exception):
    def __init__(self, status: int, body: Any):
        super().__init__(f"SMSHarbor API error {status}: {body}")
        self.status = status
        self.body = body


class SMSHarborClient:
    def __init__(self, base_url: str, api_key: str, timeout: int = 10):
        self.base_url = base_url.rstrip("/")
        self.api_key = api_key
        self.timeout = timeout

    def send(
        self,
        recipient: str,
        body: str,
        idempotency_key: str,
        device_id: Optional[str] = None,
        sim_id: Optional[str] = None,
        priority: str = "normal",
    ) -> Dict[str, Any]:
        payload: Dict[str, Any] = {
            "recipient": recipient,
            "body": body,
            "transport": "sms",
            "priority": priority,
        }
        if device_id:
            payload["device_id"] = device_id
        if sim_id:
            payload["sim_id"] = sim_id
        return self._request("POST", "/api/v1/messages", payload, {"Idempotency-Key": idempotency_key})

    def get_message(self, message_id: str) -> Dict[str, Any]:
        return self._request("GET", f"/api/v1/messages/{message_id}")

    def list_devices(self) -> Dict[str, Any]:
        return self._request("GET", "/api/v1/devices")

    @staticmethod
    def verify_webhook(timestamp: str, raw_body: bytes, signature: str, secret: str, max_skew: int = 300) -> bool:
        if not timestamp.isdigit() or abs(int(time.time()) - int(timestamp)) > max_skew:
            return False
        msg = timestamp.encode("utf-8") + b"." + raw_body
        expected = hmac.new(secret.encode("utf-8"), msg, hashlib.sha256).hexdigest()
        return hmac.compare_digest(expected, signature.lower())

    def _request(self, method: str, path: str, payload: Optional[Dict[str, Any]] = None, extra_headers: Optional[Dict[str, str]] = None) -> Dict[str, Any]:
        headers = {
            "Authorization": f"Bearer {self.api_key}",
            "Content-Type": "application/json; charset=utf-8",
        }
        if extra_headers:
            headers.update(extra_headers)
        data = json.dumps(payload, ensure_ascii=False).encode("utf-8") if payload is not None else None
        req = urllib.request.Request(self.base_url + path, data=data, headers=headers, method=method)
        try:
            with urllib.request.urlopen(req, timeout=self.timeout) as resp:
                return json.loads(resp.read().decode("utf-8"))
        except urllib.error.HTTPError as e:
            raw = e.read().decode("utf-8", errors="replace")
            try:
                body = json.loads(raw)
            except Exception:
                body = raw
            raise SMSHarborError(e.code, body) from e
