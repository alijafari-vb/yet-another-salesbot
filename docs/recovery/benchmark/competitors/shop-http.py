import sys
import tempfile
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path.cwd()))

def block_network(event, args):
    if event == "socket.connect" and isinstance(args[1], tuple):
        raise RuntimeError("The audit does not use external services")

sys.addaudithook(block_network)
from fastapi import FastAPI
from fastapi.testclient import TestClient
from database import Database
from miniapp.server import Tenant
from web_store import routes

with tempfile.TemporaryDirectory() as work:
    databases = []
    for name in ("fixture-main", "fixture-reseller"):
        db = Database(str(Path(work) / (name + ".db")))
        db.init_db(owner_id=1)
        category = db.add_category(name)
        db.add_product(category, name + "-plan", 25000, "", 30, is_auto_provision=True, auto_provision_volume_gb=10)
        databases.append(db)
    app = FastAPI()
    app.include_router(routes.router)
    async def bot_name(_tenant):
        return "fixture_bot"
    with patch.object(routes, "get_bot_username", bot_name), TestClient(app) as client:
        for i in [0, 1]:
            tenant = Tenant(databases[i], "fixture", str(i) if i else "")
            app.dependency_overrides[routes.get_tenant] = lambda: tenant
            result = client.get("/api/web/catalog")
            if i == 0:
                assert result.status_code == 200 and result.json()["categories"][0]["products"][0]["name"] == "fixture-main-plan", result.text
            else:
                assert result.status_code == 404 and "fixture-reseller" not in result.text, result.text
    print("public catalog main 200 with its plan; reseller catalog 404")
