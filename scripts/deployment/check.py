#!/usr/bin/env python3
"""Synthetic release gate checks. No GitHub, SSH, Docker, SQL or production."""
import copy
import json
import os
import subprocess
import tempfile
import unittest
from pathlib import Path

import preflight as p

ROOT = Path(__file__).resolve().parents[2]
SHA = "a" * 40
POLICY = {
    "host": "fixture.invalid",
    "engine_id": "fixture-engine",
    "network_id": "b" * 64,
    "current_sha": SHA,
    "containers": {"partner_php": "c" * 64, "partner_nginx": "d" * 64},
}


def containers():
    records = []
    for name in p.SERVICES:
        local, target = ("docker/php/php.ini", "/usr/local/etc/php/conf.d/custom.ini") \
            if name == "partner_php" else ("docker/nginx/default.conf.template",
                                           "/etc/nginx/templates/default.conf.template")
        records.append({
            "Name": "/" + name, "Id": POLICY["containers"][name],
            "Config": {"Labels": {"com.docker.compose.project": "partner-management",
                                  "com.docker.compose.service": name,
                                  "com.docker.compose.project.config_files": p.COMPOSE}},
            "State": {"Status": "running"}, "HostConfig": {"Privileged": False},
            "NetworkSettings": {"Networks": {"shared_network": {
                "NetworkID": POLICY["network_id"]}}},
            "Mounts": [
                {"Type": "bind", "Source": str(p.PROJECT),
                 "Destination": "/var/www/html", "RW": True},
                {"Type": "bind", "Source": str(p.PROJECT / local),
                 "Destination": target, "RW": True},
            ],
        })
    return records


def fake_reads(records=None, *, drift=False, network_id=None):
    calls = []
    counts = {"engine": 0}
    def run(argv):
        calls.append(tuple(argv))
        if argv[0] == p.RUNUSER:
            args = argv[-2:]
            return {
                ("rev-parse", "--show-toplevel"): str(p.PROJECT),
                ("branch", "--show-current"): "master",
                ("rev-parse", "HEAD"): SHA,
            }[tuple(args)]
        assert argv[0] == p.DOCKER
        args = argv[1:]
        if args[:2] == ["context", "show"]:
            return "default"
        if args[:2] == ["context", "inspect"]:
            return "unix:///var/run/docker.sock"
        if args[:2] == ["info", "--format"]:
            if args[2] == "{{.ID}}":
                counts["engine"] += 1
                return "different" if drift and counts["engine"] > 1 else POLICY["engine_id"]
            return {"{{.Name}}": POLICY["host"], "{{.OSType}}": "linux"}[args[2]]
        if args[:2] == ["network", "inspect"]:
            return json.dumps([{"Name":"shared_network",
                                "Id":network_id or POLICY["network_id"],
                                "Driver":"bridge","Scope":"local"}])
        if args[:3] == ["inspect", "--type", "container"]:
            return json.dumps(records if records is not None else containers())
        raise AssertionError("unexpected command")
    return run, calls


def yaml_load():
    # PyYAML BaseLoader keeps the key 'on' as a string across YAML 1.1/1.2.
    import yaml
    return yaml.load((ROOT / ".github/workflows/deploy.yml").read_text(),
                     Loader=yaml.BaseLoader)


class Gates(unittest.TestCase):
    def test_workflow_scope(self):
        w = yaml_load()
        self.assertEqual(set(w["on"]), {"workflow_dispatch"})
        self.assertEqual(w["on"]["workflow_dispatch"]["inputs"]["release_sha"]["required"], "true")
        self.assertEqual(w["permissions"], {"contents": "read"})
        self.assertEqual(w["concurrency"], {
            "group": "partner-management-production", "cancel-in-progress": "false"})
        self.assertEqual(set(w["jobs"]), {"deploy"})
        j = w["jobs"]["deploy"]
        self.assertEqual(j["environment"], "production")
        self.assertEqual(j["timeout-minutes"], "5")
        self.assertEqual(len(j["steps"]), 2)
        self.assertTrue(all("uses" not in s and s["shell"] == "bash" for s in j["steps"]))
        self.assertEqual(j["steps"][0]["env"], {
            "RELEASE_SHA": "${{ inputs.release_sha }}", "GH_TOKEN": "${{ github.token }}"})
        self.assertNotIn("${{", j["steps"][0]["run"])
        self.assertNotIn("secrets.", (ROOT / ".github/workflows/deploy.yml").read_text())

    def test_release_gate_with_fake_gh(self):
        source = yaml_load()["jobs"]["deploy"]["steps"][0]["run"]
        with tempfile.TemporaryDirectory() as directory:
            gh = Path(directory) / "gh"
            gh.write_text('#!/bin/bash\n'
                'printf "%s\\n" "$*" >> "$MOCK_CALLS"\n'
                '[[ "$MOCK_RESPONSE" != error ]] || exit 1\n'
                'printf "%s\\n" "$MOCK_RESPONSE"\n')
            gh.chmod(0o700)
            marker = Path(directory) / "calls"
            env = {"PATH": directory + ":/usr/bin:/bin",
                   "GITHUB_REPOSITORY": "irvansindy/partner-management",
                   "GITHUB_EVENT_NAME": "workflow_dispatch",
                   "GITHUB_REF": "refs/heads/master", "GITHUB_SHA": SHA,
                   "RELEASE_SHA": SHA, "MOCK_RESPONSE": SHA,
                   "MOCK_CALLS": str(marker)}
            cases = [
                ({}, 0, "PASS: exact release identity", True),
                ({"GITHUB_REPOSITORY": "wrong/repo"}, 42, "RELEASE_IDENTITY_REJECTED", False),
                ({"GITHUB_EVENT_NAME": "push"}, 42, "RELEASE_IDENTITY_REJECTED", False),
                ({"GITHUB_REF": "refs/heads/development"}, 42, "RELEASE_IDENTITY_REJECTED", False),
                ({"GITHUB_REF": "refs/tags/v1"}, 42, "RELEASE_IDENTITY_REJECTED", False),
                ({"RELEASE_SHA": SHA[:8]}, 42, "RELEASE_IDENTITY_REJECTED", False),
                ({"RELEASE_SHA": "$(echo injected)"}, 42, "RELEASE_IDENTITY_REJECTED", False),
                ({"GITHUB_SHA": "f" * 40}, 42, "RELEASE_IDENTITY_REJECTED", False),
                ({"MOCK_RESPONSE": "f" * 40}, 42, "MASTER_CHANGED", True),
                ({"MOCK_RESPONSE": "error"}, 42, "MASTER_LOOKUP_FAILED", True),
            ]
            for changes, code, evidence, invokes_gh in cases:
                with self.subTest(changes=changes):
                    marker.unlink(missing_ok=True)
                    result = subprocess.run(["/bin/bash", "-c", source],
                        env={**env, **changes}, text=True, capture_output=True, timeout=5)
                    self.assertEqual(result.returncode, code, result.stderr)
                    self.assertIn(evidence, result.stdout)
                    self.assertEqual(marker.exists(), invokes_gh)

    def test_unconditional_hold(self):
        step = yaml_load()["jobs"]["deploy"]["steps"][1]["run"]
        for argv in (["/bin/bash", "-c", step], ["/bin/bash", str(ROOT / "deploy.sh")],
                     ["/bin/bash", str(ROOT / "deploy.sh"), "--apply", SHA]):
            with tempfile.TemporaryDirectory() as directory:
                r = subprocess.run(argv, cwd=directory, env={"PATH": directory},
                    capture_output=True, text=True, timeout=5)
                self.assertEqual(r.returncode, 42)
                self.assertIn("HOLD", r.stdout + r.stderr)
                self.assertEqual(list(Path(directory).iterdir()), [])

    def test_policy_rejects_missing_or_bad_identity(self):
        for k, val in [("current_sha", "a"*8), ("network_id", "wrong"),
                       ("containers", {"partner_php": "f"*64}), ("host", "a;echo")]:
            case = copy.deepcopy(POLICY)
            case[k] = val
            with self.assertRaises(p.Blocked):
                p.validate_policy(case)

    def test_readonly_profile(self):
        run, calls = fake_reads()
        p.verify(POLICY, run, POLICY["host"], {})
        self.assertTrue(calls)
        for command in calls:
            if command[0] == p.DOCKER:
                self.assertIn(command[1], {"context", "info", "network", "inspect"})
            else:
                self.assertEqual(command[0], p.RUNUSER)

    def test_host_and_overrides_before_any_command(self):
        for host, env in [("wrong", {}), *[(POLICY["host"], {key: ""})
                                          for key in p.OVERRIDES]]:
            run, calls = fake_reads()
            with self.assertRaises(p.Blocked):
                p.verify(POLICY, run, host, env)
            self.assertEqual(calls, [])

    def test_engine_drift_and_network_drift(self):
        for kwargs in ({"drift": True}, {"network_id": "f"*64}):
            run, calls = fake_reads(**kwargs)
            with self.assertRaises(p.Blocked):
                p.verify(POLICY, run, POLICY["host"], {})

    def test_container_drift(self):
        for mutate in (
            lambda c: c[0].update(Id="e"*64),
            lambda c: c[0]["State"].update(Status="exited"),
            lambda c: c[0]["HostConfig"].update(Privileged=True),
            lambda c: c[0]["Config"]["Labels"].update({"com.docker.compose.project":"wrong"}),
            lambda c: c[0]["Mounts"][0].update(Source="/tmp"),
            lambda c: c[0]["Mounts"].append(c[0]["Mounts"][0]),
            lambda c: c[0]["NetworkSettings"]["Networks"]["shared_network"].update(NetworkID="e"*64),
        ):
            records = containers()
            mutate(records)
            run, _ = fake_reads(records)
            with self.assertRaises(p.Blocked):
                p.verify(POLICY, run, POLICY["host"], {})


if __name__ == "__main__":
    unittest.main(verbosity=2)
