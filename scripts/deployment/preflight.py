#!/usr/bin/env python3
"""Candidate read-only identity gate. Never a deploy or cleanup executor.

Review and install a trusted, root-owned copy separately before any live use.
All expected identities come from a root-owned local policy, not repository
values or an untrusted workflow argument. No secrets or raw inspect output
are printed. This gate does NOT certify database/backup/restore compatibility.
"""
import argparse
import json
import os
import re
import stat
import subprocess
from pathlib import Path

PROJECT = Path("/var/www/html/partner-management")
COMPOSE = str(PROJECT / "docker-compose.server.yml")
DOCKER = "/usr/bin/docker"
GIT = "/usr/bin/git"
RUNUSER = "/usr/sbin/runuser"
OVERRIDES = ("DOCKER_HOST", "DOCKER_CONTEXT", "DOCKER_CONFIG",
             "DOCKER_TLS_VERIFY", "DOCKER_CERT_PATH", "DOCKER_API_VERSION")
SERVICES = ("partner_php", "partner_nginx")
FIELDS = {"host", "engine_id", "network_id", "current_sha", "containers"}


class Blocked(Exception):
    pass


def require(ok, reason):
    if not ok:
        raise Blocked(reason)


def validate_policy(p):
    require(isinstance(p, dict) and set(p) == FIELDS, "POLICY_SCHEMA")
    require(isinstance(p["host"], str) and
            re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9.-]{0,252}", p["host"]),
            "POLICY_HOST")
    require(isinstance(p["engine_id"], str) and
            re.fullmatch(r"[A-Za-z0-9:-]{1,128}", p["engine_id"]),
            "POLICY_ENGINE_ID")
    require(isinstance(p["current_sha"], str) and
            re.fullmatch(r"[0-9a-f]{40}", p["current_sha"]), "POLICY_SHA")
    require(isinstance(p["network_id"], str) and
            re.fullmatch(r"[0-9a-f]{64}", p["network_id"]), "POLICY_NETWORK")
    c = p["containers"]
    require(isinstance(c, dict) and set(c) == set(SERVICES) and
            all(isinstance(cid, str) and re.fullmatch(r"[0-9a-f]{64}", cid)
                for cid in c.values()) and len(set(c.values())) == 2,
            "POLICY_CONTAINERS")
    return p


def trusted_parents(path):
    require(path.is_absolute() and path == path.resolve(), "UNTRUSTED_PATH")
    for parent in path.parents:
        s = parent.lstat()
        require(stat.S_ISDIR(s.st_mode) and s.st_uid == 0 and
                not s.st_mode & 0o022, "UNTRUSTED_PARENT")


def read_policy(path):
    trusted_parents(path)
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, "rb") as f:
        s = os.fstat(f.fileno())
        require(stat.S_ISREG(s.st_mode) and s.st_uid == 0 and
                not s.st_mode & 0o077 and s.st_size <= 8192, "POLICY_PERMISSIONS")
        return validate_policy(json.loads(f.read(8193)))


def command(argv):
    # Fixed absolute binaries, no shell, no inherited Docker/Git configuration
    # overrides. Never print command output, which can contain application env.
    try:
        result = subprocess.run(argv, stdin=subprocess.DEVNULL,
            stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
            env={"PATH": "/usr/bin:/bin:/usr/sbin:/sbin", "LANG": "C",
                 "HOME": "/root", "GIT_OPTIONAL_LOCKS": "0",
                 "GIT_CONFIG_NOSYSTEM": "1", "GIT_CONFIG_GLOBAL": "/dev/null"},
            timeout=20, check=True, text=True)
        return result.stdout.strip()
    except (OSError, subprocess.SubprocessError, UnicodeError):
        raise Blocked("READ_ONLY_COMMAND_FAILED") from None


def inspect_containers(items, policy):
    require(isinstance(items, list) and len(items) == 2, "CONTAINER_COUNT")
    found = {c["Name"]: c for c in items}
    require(set(found) == {"/" + name for name in SERVICES}, "CONTAINER_NAMES")
    for name in SERVICES:
        c = found["/" + name]
        require(c["Id"] == policy["containers"][name], "CONTAINER_ID")
        labels = c["Config"]["Labels"]
        require(labels.get("com.docker.compose.project") == "partner-management"
                and labels.get("com.docker.compose.service") == name
                and labels.get("com.docker.compose.project.config_files") == COMPOSE,
                "COMPOSE_IDENTITY")
        require(c["State"]["Status"] == "running" and
                c["HostConfig"]["Privileged"] is False, "CONTAINER_STATE")
        nets = c["NetworkSettings"]["Networks"]
        require(set(nets) == {"shared_network"} and
                nets["shared_network"]["NetworkID"] == policy["network_id"],
                "NETWORK_MEMBERSHIP")
        extra = ("docker/php/php.ini", "/usr/local/etc/php/conf.d/custom.ini") \
            if name == "partner_php" else ("docker/nginx/default.conf.template",
                                           "/etc/nginx/templates/default.conf.template")
        expected = {("bind", str(PROJECT), "/var/www/html", True),
                    ("bind", str(PROJECT / extra[0]), extra[1], True)}
        actual = [(m["Type"], m["Source"], m["Destination"], m["RW"])
                  for m in c["Mounts"]]
        require(len(actual) == 2 and set(actual) == expected, "MOUNT_IDENTITY")


def verify(p, run, host, environ):
    validate_policy(p)
    require(host == p["host"], "HOST_IDENTITY")
    require(not any(k in environ for k in OVERRIDES), "DOCKER_OVERRIDE")
    def docker(*args):
        return run([DOCKER, *args])
    def git(*args):
        return run([RUNUSER, "-u", "www-data", "--", GIT, "--no-optional-locks",
                    "-c", "core.fsmonitor=false", "-C", str(PROJECT), *args])
    require(git("rev-parse", "--show-toplevel") == str(PROJECT), "PROJECT_ROOT")
    require(git("branch", "--show-current") == "master", "PROJECT_BRANCH")
    require(git("rev-parse", "HEAD") == p["current_sha"], "CURRENT_SHA")
    # Production has known local/untracked files and mode-only drift.
    # Full collision audit belongs to C-09.4, not this identity gate.
    def engine():
        require(docker("context", "show") == "default", "DOCKER_CONTEXT")
        require(docker("context", "inspect", "default", "--format",
                       '{{(index .Endpoints "docker").Host}}')
                == "unix:///var/run/docker.sock", "DOCKER_ENDPOINT")
        require(docker("info", "--format", "{{.ID}}") == p["engine_id"],
                "DOCKER_ENGINE")
        require(docker("info", "--format", "{{.Name}}") == p["host"],
                "DOCKER_NAME")
        require(docker("info", "--format", "{{.OSType}}") == "linux", "DOCKER_OS")
    engine()
    network = json.loads(docker("network", "inspect", "shared_network"))
    require(isinstance(network, list) and len(network) == 1 and
            network[0]["Name"] == "shared_network" and
            network[0]["Id"] == p["network_id"] and
            network[0]["Driver"] == "bridge" and network[0]["Scope"] == "local",
            "NETWORK_IDENTITY")
    inspect_containers(json.loads(docker("inspect", "--type", "container",
                                        *SERVICES)), p)
    engine()
    require(git("rev-parse", "HEAD") == p["current_sha"], "CURRENT_SHA_DRIFT")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--policy", required=True, type=Path)
    args = parser.parse_args()
    try:
        require(os.geteuid() == 0, "REQUIRES_ROOT")
        script = Path(os.path.abspath(__file__))
        trusted_parents(script)
        ss = script.lstat()
        require(stat.S_ISREG(ss.st_mode) and ss.st_uid == 0 and
                not ss.st_mode & 0o022 and PROJECT not in script.parents,
                "UNTRUSTED_EXECUTOR")
        sock = Path("/var/run/docker.sock").stat()
        require(stat.S_ISSOCK(sock.st_mode) and sock.st_uid == 0,
                "DOCKER_SOCKET")
        p = read_policy(args.policy)
        verify(p, command, os.uname().nodename, os.environ)
    except Blocked as exc:
        print("BLOCKED:", exc)
        return 42
    except (OSError, ValueError, KeyError, TypeError, AttributeError):
        print("BLOCKED: INVALID_OR_UNREADABLE_EVIDENCE")
        return 42
    print("PASS: read-only identity gate; DEPLOYMENT HOLD remains")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
