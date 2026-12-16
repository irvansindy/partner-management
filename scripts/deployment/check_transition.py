"""Offline review of the transition template; no CLI rendering or Docker calls."""
import copy
import ipaddress
from pathlib import Path
import re
import unittest

import yaml

ROOT = Path(__file__).resolve().parents[2]
TEMPLATE = ROOT / "docker-compose.transition.yml.example"
HOLD = "__REVIEW_REQUIRED__"


def environment_map(raw):
    if isinstance(raw, dict):
        return raw
    if isinstance(raw, list):
        result = {}
        for item in raw:
            if not isinstance(item, str):
                raise ValueError("INVALID_ENVIRONMENT")
            key, sep, value = item.partition("=")
            if not sep or not key or key in result:
                raise ValueError("INVALID_ENVIRONMENT")
            result[key] = value
        return result
    raise ValueError("INVALID_ENVIRONMENT")


def validate_extra_hosts(raw):
    """Accept explicit literal Compose mappings, without guessing or rewriting."""
    if isinstance(raw, dict) and raw:
        entries = list(raw.items())
    elif isinstance(raw, list) and raw:
        entries = []
        for item in raw:
            if not isinstance(item, str):
                raise ValueError("INVALID_EXTRA_HOSTS")
            # Split only the first separator; preserve IPv6 addresses.
            match = re.fullmatch(r"([^:=]+)[:=](.+)", item)
            if match is None:
                raise ValueError("INVALID_EXTRA_HOSTS")
            entries.append(match.groups())
    else:
        raise ValueError("MISSING_EXTRA_HOSTS")
    for name, target in entries:
        if not isinstance(name, str) or not re.fullmatch(
            r"[A-Za-z0-9][A-Za-z0-9_.-]*", name
        ):
            raise ValueError("INVALID_EXTRA_HOSTS")
        if not isinstance(target, str):
            raise ValueError("INVALID_EXTRA_HOSTS")
        if target == "host-gateway":
            continue
        if target.startswith("[") and target.endswith("]"):
            target = target[1:-1]
        if "%" in target:
            raise ValueError("INVALID_EXTRA_HOSTS")
        try:
            ipaddress.ip_address(target)
        except ValueError:
            raise ValueError("REVIEW_EXTRA_HOSTS") from None
    return copy.deepcopy(raw)


def resolve_runtime_contract(template, legacy):
    """Pure model helper for synthetic tests only in this checkpoint."""
    services = legacy.get("services")
    if not isinstance(services, dict) or set(services) != {
        "partner_php", "partner_nginx"
    }:
        raise ValueError("INVALID_SERVICE_INVENTORY")
    php = services["partner_php"]
    nginx = services["partner_nginx"]
    if not isinstance(php, dict) or not isinstance(nginx, dict):
        raise ValueError("INVALID_SERVICE_INVENTORY")
    php_env = environment_map(php.get("environment"))
    nginx_env = environment_map(nginx.get("environment"))
    if set(php_env) != {"PHP_OPCACHE_ENABLE"}:
        raise ValueError("REVIEW_PHP_ENVIRONMENT")
    if nginx_env != {"PHP_HOST": "partner_php"}:
        raise ValueError("REVIEW_NGINX_ENVIRONMENT")
    opcache = php_env["PHP_OPCACHE_ENABLE"]
    if type(opcache) not in (str, int) or str(opcache) not in {"0", "1"}:
        raise ValueError("REVIEW_OPCACHE_VALUE")
    hosts = validate_extra_hosts(php.get("extra_hosts"))
    result = copy.deepcopy(template)
    result["services"]["partner_php"]["extra_hosts"] = hosts
    result["services"]["partner_php"]["environment"]["PHP_OPCACHE_ENABLE"] = str(opcache)
    return result


class TransitionChecks(unittest.TestCase):
    def setUp(self):
        self.model = yaml.safe_load(TEMPLATE.read_text(encoding="utf-8"))
        self.php = self.model["services"]["partner_php"]
        self.nginx = self.model["services"]["partner_nginx"]

    @staticmethod
    def legacy(hosts, opcache="1"):
        return {
            "services": {
                "partner_php": {
                    "extra_hosts": hosts,
                    "environment": {"PHP_OPCACHE_ENABLE": opcache},
                },
                "partner_nginx": {"environment": ["PHP_HOST=partner_php"]},
            }
        }

    def test_only_expected_project_services_and_existing_network(self):
        self.assertEqual(set(self.model), {"name", "services", "networks"})
        self.assertEqual(self.model["name"], "partner-management")
        self.assertEqual(set(self.model["services"]), {"partner_php", "partner_nginx"})
        self.assertEqual(
            self.model["networks"],
            {"shared_network": {"external": True, "name": "shared_network"}},
        )
        for name, service in self.model["services"].items():
            self.assertEqual(service["container_name"], name)
            self.assertEqual(service["networks"], ["shared_network"])
            self.assertEqual(service["restart"], "unless-stopped")

    def test_no_build_pull_or_unreviewed_runtime_options(self):
        common = {
            "image", "pull_policy", "profiles", "container_name", "restart",
            "environment", "networks", "volumes",
        }
        self.assertEqual(set(self.php), common | {"working_dir", "extra_hosts"})
        self.assertEqual(set(self.nginx), common | {"ports", "depends_on"})
        for service, variable in (
            (self.php, "PM_TRANSITION_PHP_IMAGE"),
            (self.nginx, "PM_TRANSITION_NGINX_IMAGE"),
        ):
            self.assertEqual(service["pull_policy"], "never")
            self.assertEqual(service["profiles"], ["transition-hold"])
            self.assertRegex(service["image"], r"^\$\{" + variable + r":\?[^}]+\}$")
        self.assertEqual(self.php["working_dir"], "/var/www/html")

    def test_review_hold_is_explicit_and_network_contract_is_unresolved(self):
        self.assertEqual(self.php["extra_hosts"], HOLD)
        self.assertEqual(self.php["environment"], {"PHP_OPCACHE_ENABLE": HOLD})
        self.assertEqual(self.nginx["environment"], {"PHP_HOST": "partner_php"})
        self.assertEqual(self.nginx["ports"], ["8084:80"])
        self.assertEqual(self.nginx["depends_on"], ["partner_php"])

    def test_exact_bind_targets_sources_and_modes(self):
        expected = {
            "partner_php": {
                "/var/www/html": ("PM_TRANSITION_RELEASE_DIR", "", True),
                "/var/www/html/.env": ("PM_TRANSITION_ENV_FILE", "", True),
                "/var/www/html/storage": ("PM_TRANSITION_STORAGE_DIR", "", False),
                "/var/www/html/bootstrap/cache": ("PM_TRANSITION_BOOTSTRAP_CACHE", "", False),
                "/usr/local/etc/php/conf.d/custom.ini": ("PM_TRANSITION_PHP_INI", "", True),
            },
            "partner_nginx": {
                "/var/www/html/public": ("PM_TRANSITION_RELEASE_DIR", "/public", True),
                "/var/www/html/storage/app/public": ("PM_TRANSITION_STORAGE_DIR", "/app/public", True),
                "/etc/nginx/templates/default.conf.template": ("PM_TRANSITION_NGINX_TEMPLATE", "", True),
            },
        }
        for name, service in self.model["services"].items():
            mounts = service["volumes"]
            self.assertEqual(len(mounts), len(expected[name]))
            self.assertEqual({m["target"] for m in mounts}, set(expected[name]))
            for m in mounts:
                variable, suffix, read_only = expected[name][m["target"]]
                self.assertEqual(set(m), {"type", "source", "target", "read_only", "bind"})
                self.assertEqual(m["type"], "bind")
                self.assertIs(m["read_only"], read_only)
                self.assertEqual(m["bind"], {"create_host_path": False})
                self.assertRegex(
                    m["source"],
                    r"^\$\{" + variable + r":\?[^}]+\}" + re.escape(suffix) + r"$",
                )

    def test_preserves_complete_legacy_host_list_and_mapping(self):
        for hosts in (
            ["host.docker.internal:host-gateway", "example.test=192.0.2.10", "v6.test=[2001:db8::1]"],
            {"example.test": "192.0.2.10", "host.docker.internal": "host-gateway"},
        ):
            with self.subTest(kind=type(hosts).__name__):
                legacy = self.legacy(hosts, 0)
                resolved = resolve_runtime_contract(self.model, legacy)
                self.assertEqual(resolved["services"]["partner_php"]["extra_hosts"], hosts)
                self.assertEqual(resolved["services"]["partner_php"]["environment"], {"PHP_OPCACHE_ENABLE": "0"})
                self.assertEqual(resolved["services"]["partner_nginx"], self.nginx)
                self.assertEqual(self.php["extra_hosts"], HOLD)
                self.assertIsNot(resolved["services"]["partner_php"]["extra_hosts"], hosts)

    def test_rejects_missing_dynamic_or_malformed_host_mappings(self):
        for hosts in (None, [], {}, HOLD, ["bad"], ["somehost=${UNREVIEWED}"],
                      {"host": "not-an-ip"}, {"host": None}, ["=192.0.2.1"]):
            with self.subTest(kind=type(hosts).__name__):
                with self.assertRaises(ValueError):
                    resolve_runtime_contract(self.model, self.legacy(hosts))

    def test_rejects_unknown_or_ambiguous_environment(self):
        hosts = ["example.test=192.0.2.1"]
        for value in (True, None, "${OPCACHE}", "true", "2"):
            with self.assertRaises(ValueError):
                resolve_runtime_contract(self.model, self.legacy(hosts, value))
        for bad in (
            {"PHP_OPCACHE_ENABLE": "1", "UNKNOWN": "value"},
            ["PHP_OPCACHE_ENABLE=1", "PHP_OPCACHE_ENABLE=0"],
            ["PHP_OPCACHE_ENABLE"],
        ):
            legacy = self.legacy(hosts)
            legacy["services"]["partner_php"]["environment"] = bad
            with self.assertRaises(ValueError):
                resolve_runtime_contract(self.model, legacy)
        legacy = self.legacy(hosts)
        legacy["services"]["partner_nginx"]["environment"] = {"PHP_HOST": "unknown"}
        with self.assertRaises(ValueError):
            resolve_runtime_contract(self.model, legacy)

    def test_every_required_variable_has_no_default(self):
        text = TEMPLATE.read_text(encoding="utf-8")
        variables = re.findall(r"\$\{([^}]+)\}", text)
        self.assertEqual(
            {v.split(":?", 1)[0] for v in variables},
            {"PM_TRANSITION_PHP_IMAGE", "PM_TRANSITION_NGINX_IMAGE",
             "PM_TRANSITION_RELEASE_DIR", "PM_TRANSITION_ENV_FILE",
             "PM_TRANSITION_STORAGE_DIR", "PM_TRANSITION_BOOTSTRAP_CACHE",
             "PM_TRANSITION_PHP_INI", "PM_TRANSITION_NGINX_TEMPLATE"},
        )
        self.assertTrue(all(":?" in v and v.split(":?", 1)[1] for v in variables))


if __name__ == "__main__":
    unittest.main(verbosity=2)
