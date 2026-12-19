"""Forward updates already admitted by the staging polling broker to the Worker."""

import json
import re
import urllib.error
import urllib.request
from urllib.parse import urlsplit


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def worker_delivery(config):
    url = config["url"]
    address = urlsplit(url)
    if (address.scheme != "https" or not re.fullmatch(r"yasb-staging\.[a-z0-9-]+\.workers\.dev", address.netloc)
            or address.path != "/webhook" or address.query or address.fragment):
        raise ValueError("Invalid staging Worker URL")
    secrets = config["secrets"]
    if (set(secrets) != {"primary", "seller"} or secrets["primary"] == secrets["seller"]
            or any(not re.fullmatch(r"[A-Za-z0-9_-]{1,256}", value) for value in secrets.values())):
        raise ValueError("Invalid staging webhook credentials")
    opener = urllib.request.build_opener(NoRedirect())

    def deliver(identity, update):
        body = json.dumps(update, ensure_ascii=False, allow_nan=False, separators=(",", ":")).encode()
        if len(body) > 65536:
            return False
        request = urllib.request.Request(
            url + "?channel=" + identity.role, data=body, method="POST",
            headers={"Content-Type": "application/json", "User-Agent": "YASB-Staging-Telegram/1",
                     "X-Telegram-Bot-Api-Secret-Token": secrets[identity.role]},
        )
        try:
            with opener.open(request, timeout=30) as response:
                # HTTP 200 alone could mean the Worker discarded a filtered or unsupported update.
                return response.status == 200 and response.headers.get("X-YASB-Telegram-Ingress") == "core"
        except (OSError, urllib.error.URLError):
            return False

    return deliver
