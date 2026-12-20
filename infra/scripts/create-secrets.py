#!/usr/bin/env python3
"""Create local Compose secret files without printing their contents.

These files are plain text on the Docker host. Compose mounts them read-only.
They are not encrypted Swarm secrets.

Existing files are left unchanged. Values are never printed.
Ed25519 pairs are generated with the runtime image's PHP sodium extension.
"""

import base64
import os
import secrets
import stat
import subprocess
from pathlib import Path

PASSWORDS = (
    "app_tenant_password",
    "app_login_password",
    "app_superadmin_password",
    "app_migrator_password",
    "redis_admin_password",
    "redis_tenant_password",
    "redis_login_password",
    "redis_platform_password",
)

APP_KEYS = (
    "tenant_app_key",
    "platform_app_key",
)

ED25519 = (
    ("login_request_tenant_private", "login_request_tenant_public"),
    ("login_request_platform_private", "login_request_platform_public"),
    ("login_response_private", "login_response_public"),
)

root = Path(__file__).resolve().parents[1] / "secrets"
root.mkdir(mode=0o700, exist_ok=True)

def write_secret(path: Path, content: str) -> None:
    if path.exists():
        print(f"exists {path.name}")
        return
    path.write_text(content if content.endswith("\n") else content + "\n", encoding="utf-8")
    os.chmod(path, stat.S_IRUSR | stat.S_IWUSR)
    print(f"created {path.name}")


def ed25519_pair() -> tuple[str, str]:
    php = (
        "$kp = sodium_crypto_sign_keypair();"
        "echo base64_encode(sodium_crypto_sign_secretkey($kp)), PHP_EOL;"
        "echo base64_encode(sodium_crypto_sign_publickey($kp)), PHP_EOL;"
    )
    result = subprocess.run(
        ["docker", "run", "--rm", "--entrypoint", "php", "pos-api:runtime", "-r", php],
        check=True,
        capture_output=True,
        text=True,
    )
    secret, public = result.stdout.strip().splitlines()
    return secret, public


for name in PASSWORDS:
    write_secret(root / name, secrets.token_urlsafe(32))

for name in APP_KEYS:
    write_secret(root / name, "base64:" + base64.b64encode(secrets.token_bytes(32)).decode("ascii"))

for private_name, public_name in ED25519:
    private_path = root / private_name
    public_path = root / public_name
    if private_path.exists() and public_path.exists():
        print(f"exists {private_name}")
        print(f"exists {public_name}")
        continue
    private, public = ed25519_pair()
    write_secret(private_path, private)
    write_secret(public_path, public)
