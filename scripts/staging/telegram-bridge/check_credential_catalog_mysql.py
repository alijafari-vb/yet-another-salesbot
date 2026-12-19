"""CI-only real MySQL regression: fictional schema with unusual identifiers."""
import os
import subprocess
from unittest.mock import patch
import deploy_primary as deploy

def query(statement, database=False):
    command=["mysql","--protocol=TCP","--host=127.0.0.1","--port=3306","--user=root",
             "--default-character-set=utf8mb4","--binary-mode","--local-infile=0",
             "--batch","--skip-column-names"]
    if database: command.append("yasb")
    return subprocess.run(command,input=statement.encode(),stdout=subprocess.PIPE,
                          stderr=subprocess.PIPE,check=True,timeout=30).stdout.strip()

def main():
    # Only the ephemeral regression service, never a staging/prod server.
    if os.environ.get("GITHUB_ACTIONS")!="true" or os.environ.get("MYSQL_PWD")!="ci-local-password":
        raise RuntimeError("CI service required")
    query("CREATE DATABASE yasb CHARACTER SET utf8mb4;")
    try:
        query("""CREATE TABLE `میراث``آرشیو-۲` (`api_key` VARCHAR(80) CHARACTER SET latin1);
                 INSERT INTO `میراث``آرشیو-۲` VALUES ('café-pass');
                 CREATE TABLE `other table` (`شرح مشتری` VARCHAR(80));
                 INSERT INTO `other table` VALUES ('unrelated-only');
                 CREATE TABLE PaySetting (NamePay VARCHAR(80), ValuePay TEXT);
                 INSERT INTO PaySetting VALUES ('merchantKey','fictional-test-key');
                 """, True)
        with patch.object(deploy,"sql",side_effect=lambda name,statement:query(statement,True)):
            assert deploy.secret_values()==["café-pass","fictional-test-key"]
        print("Real MySQL credential catalog regression passed")
    finally:
        query("DROP DATABASE yasb;")

if __name__=="__main__": main()
