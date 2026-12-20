#!/usr/bin/env python3
"""Apply infra/postgres/roles.sql using secret files. Does not print secret values."""

import subprocess
import sys
from pathlib import Path

if len(sys.argv) != 2 or sys.argv[1] not in {"pos", "pos_test"}:
    sys.stderr.write("usage: apply-roles.py pos|pos_test\n")
    sys.exit(2)

database = sys.argv[1]
infra = Path(__file__).resolve().parents[1]
secret_dir = infra / "secrets"


def dollar(value: str) -> str:
    tag = "pw"
    while f"${tag}$" in value:
        tag += "x"
    return f"${tag}${value}${tag}$"


def read_secret(name: str) -> str:
    value = (secret_dir / name).read_text(encoding="utf-8").strip()
    if value == "":
        sys.stderr.write(f"missing secret file {name}\n")
        sys.exit(1)
    return value


settings = {
    "pos.bootstrap.tenant_password": read_secret("app_tenant_password"),
    "pos.bootstrap.login_password": read_secret("app_login_password"),
    "pos.bootstrap.superadmin_password": read_secret("app_superadmin_password"),
    "pos.bootstrap.migrator_password": read_secret("app_migrator_password"),
}

statements = [
    f"SELECT set_config('{name}', {dollar(value)}, false);"
    for name, value in settings.items()
]
script = "\n".join(statements) + "\n" + (infra / "postgres" / "roles.sql").read_text(encoding="utf-8")

result = subprocess.run(
    [
        "docker",
        "compose",
        "exec",
        "-T",
        "postgres",
        "psql",
        "-U",
        "pos",
        "-d",
        database,
        "-v",
        "ON_ERROR_STOP=1",
        "-q",
    ],
    input=script.encode("utf-8"),
    cwd=infra,
    capture_output=True,
)

if result.returncode != 0:
    sys.stderr.write(f"role bootstrap failed for {database}\n")
    sys.exit(result.returncode)

print(f"roles applied to {database}")
