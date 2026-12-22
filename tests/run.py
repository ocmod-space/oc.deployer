"""Exercise the standalone deployer artifact in disposable directories."""
import base64
import hashlib
import http.client
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import sys
import tempfile
import time
from urllib.parse import urlencode

sys.dont_write_bytecode = True
from diagnostics import exercise

project = Path(__file__).resolve().parents[1]
php = sys.argv[1] if len(sys.argv) > 1 else "php"
env = os.environ.copy()
for setting in ("OC_DEPLOYER_CONFIG", "OC_DEPLOYER_STATE_DIR", "OC_DEPLOYER_PASSWORD"):
    env.pop(setting, None)


def run(*arguments, cwd=None, check=True, process_env=None):
    return subprocess.run([php, "-n", *arguments], cwd=cwd, env=process_env or env, check=check,
                          text=True, capture_output=True)


php_options = []

if run("-r", "exit(extension_loaded('json') ? 0 : 1);", check=False).returncode:
    php_options.extend(["-d", "extension=" + env.get("DEPLOYER_TEST_JSON_EXTENSION", "json")])


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def start_server(root, router, server_env, php_command, extra_options=()):
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 0))
        port = probe.getsockname()[1]
    command = [php_command, "-n", *extra_options, "-S", f"127.0.0.1:{port}", "-t", str(root)]

    if router is not None:
        command.append(str(router))

    process = subprocess.Popen(command, cwd=root, env=server_env, stderr=subprocess.PIPE)
    return process, port


def check_http(root, php_command):
    artifact = root / "oc.deployer.php"
    server, port = start_server(root, None, env, php_command)
    connection = None

    try:
        for _ in range(100):
            connection = http.client.HTTPConnection("127.0.0.1", port, timeout=3)
            try:
                connection.request("GET", "/oc.deployer.php", headers={"X-Forwarded-Proto": "https"})
                response = connection.getresponse()
                body = response.read()
                break
            except ConnectionRefusedError:
                connection.close()
                connection = None
                time.sleep(0.03)
        else:
            raise RuntimeError("HTTP test server did not start.")
        require(response.status == 403 and b"HTTPS required" in body,
                "Deployer trusted a forwarded HTTPS header on plain HTTP")
    finally:
        if connection is not None:
            connection.close()
        server.terminate()


def check_web(artifact, root, base, php_command):
    router = root / "secure-router.php"
    router.write_text("<?php $_SERVER['HTTPS'] = 'on'; require " + repr(str(artifact)) + ";\n")
    open_server, open_port = start_server(root, router, env, php_command)
    open_connection = http.client.HTTPConnection("127.0.0.1", open_port, timeout=3)

    try:
        for _ in range(100):
            try:
                open_connection.request("GET", "/" + artifact.name)
                open_response = open_connection.getresponse()
                open_html = open_response.read().decode()
                break
            except ConnectionRefusedError:
                open_connection.close()
                time.sleep(0.03)
                open_connection = http.client.HTTPConnection("127.0.0.1", open_port, timeout=3)
        else:
            raise RuntimeError("Unauthenticated web test server did not start.")
        require(open_response.status == 200 and "No HTTP password is configured" in open_html,
                "Browser operation required external configuration or hid its open-access warning")
    finally:
        open_connection.close()
        open_server.terminate()

    server_env = dict(env, OC_DEPLOYER_PASSWORD="test-web-password")
    server, port = start_server(root, router, server_env, php_command)

    def request(method, path, body=None, cookie=None, password=None):
        headers = {}
        if body is not None:
            headers["Content-Type"] = "application/x-www-form-urlencoded"
        if cookie is not None:
            headers["Cookie"] = cookie
        if password is not None:
            headers["Authorization"] = "Basic " + base64.b64encode(("deployer:" + password).encode()).decode()
        connection = http.client.HTTPConnection("127.0.0.1", port, timeout=3)
        connection.request(method, path, body=body, headers=headers)
        response = connection.getresponse()
        result = response.status, response.read().decode(), response.getheaders()
        connection.close()
        return result

    try:
        for _ in range(100):
            try:
                status, html, headers = request("GET", "/" + artifact.name)
                break
            except ConnectionRefusedError:
                time.sleep(0.03)
        else:
            raise RuntimeError("Authenticated web test server did not start.")
        require(status == 401 and "WWW-Authenticate" in str(headers), "Optional HTTP Basic control was not enforced")
        status, _, _ = request("GET", "/" + artifact.name, password="wrong")
        require(status == 401, "Incorrect HTTP Basic password was accepted")
        status, html, headers = request("GET", "/" + artifact.name, password="test-web-password")
        require(status == 200 and "oc.deployer" in html, "HTTP Basic password did not allow access")
        cookie_header = next(value for name, value in headers if name.lower() == "set-cookie")
        require("samesite=strict" in cookie_header.lower() and "secure" in cookie_header.lower() and
                "httponly" in cookie_header.lower(), "Stateless CSRF cookie attributes are incomplete")
        cookie = cookie_header.split(";", 1)[0]
        token = re.search(r'name="csrf" value="([a-f0-9]+)"', html).group(1)
        for view in ("status", "check", "backups"):
            status, html, _ = request("GET", "/" + artifact.name + "?view=" + view,
                                      cookie=cookie, password="test-web-password")
            require(status == 200 and "oc.deployer" in html, f"Web {view} view failed")
            if view == "check":
                require("Optional target branch, tag or commit" in html, "Optional check target field is missing")
        status, html, _ = request("GET", "/" + artifact.name + "?view=check&target=../unsafe", cookie=cookie,
                                  password="test-web-password")
        require(status == 400 and "Invalid target" in html, "Web check accepted an unsafe target")
        status, html, _ = request("POST", "/" + artifact.name,
                                  urlencode({"action": "update", "confirm": "yes", "csrf": token}),
                                  password="test-web-password")
        require(status == 400 and "request token is invalid" in html, "Mutation without CSRF cookie was accepted")
        status, html, _ = request("GET", "/" + artifact.name + "?action=update", cookie=cookie,
                                  password="test-web-password")
        require(status == 200 and "Operations" in html, "GET exposed a state-changing operation")
        (root / "index.php").write_text("<?php // existing shop\n")
        (root / "admin").mkdir()
        (root / "system").mkdir()
        (root / "admin/index.php").write_text("<?php // admin\n")
        (root / "system/startup.php").write_text("<?php // startup\n")
        subprocess.run(["git", "init", str(root)], check=True, capture_output=True, text=True)
        status, html, _ = request("POST", "/" + artifact.name,
                                  urlencode({"action": "install", "confirm": "yes", "csrf": token}),
                                  cookie=cookie, password="test-web-password")
        require(status == 200 and "Use Update" in html,
                "Install did not direct an existing OpenCart repository to Update")
        require((root / "deployer_random_fixture.php").is_file(), "Rejected install changed the unrelated deployer file")
    finally:
        server.terminate()

    basic_env = dict(env, OC_DEPLOYER_PASSWORD="session-test-password")
    basic_server, port = start_server(root, router, basic_env, php_command, ("-d", "session.auto_start=1"))
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=3)

    try:
        for _ in range(100):
            try:
                connection.request("GET", "/" + artifact.name, headers={"Cookie": "PHPSESSID=forged-standard-session"})
                response = connection.getresponse()
                body = response.read().decode()
                break
            except ConnectionRefusedError:
                connection.close()
                time.sleep(0.03)
                connection = http.client.HTTPConnection("127.0.0.1", port, timeout=3)
        else:
            raise RuntimeError("Automatic-session test server did not start.")
        require(response.status == 401 and "Authorization required" in body,
                "Standard PHP session bypassed optional HTTP Basic authorization")
    finally:
        connection.close()

    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=3)
    try:
        authorization = "Basic " + base64.b64encode(b"deployer:session-test-password").decode()
        connection.request("GET", "/" + artifact.name, headers={"Authorization": authorization,
                                                                     "Cookie": "PHPSESSID=forged-standard-session"})
        response = connection.getresponse()
        require(response.status == 200 and "Operations" in response.read().decode(),
                "HTTP Basic authorization failed with session.auto_start enabled")
    finally:
        connection.close()
        basic_server.terminate()


def check_web_git_cycle(artifact, base, php_command, php_options):
    remote = base / "web-remote.git"
    seed = base / "web-seed"
    shop = base / "web-installed-shop"
    state = base / "web-git-state"
    name = "deployer_http_001.php"
    seed.mkdir()
    shop.mkdir(mode=0o700)
    state.mkdir(mode=0o700)
    shutil.copy(artifact, shop / name)
    git_env = dict(env, GIT_CONFIG_NOSYSTEM="1", GIT_CONFIG_GLOBAL="/dev/null", GIT_AUTHOR_NAME="Web fixture",
                   GIT_COMMITTER_NAME="Web fixture", GIT_AUTHOR_EMAIL="web@example.invalid",
                   GIT_COMMITTER_EMAIL="web@example.invalid")

    def git(directory, *arguments):
        result = subprocess.run(["git", *arguments], cwd=directory, env=git_env,
                                capture_output=True, text=True)
        require(result.returncode == 0, "Git web fixture failed: " + result.stderr)
        return result.stdout.strip()

    git(base, "init", "--bare", "--initial-branch=3.x", str(remote))
    git(seed, "init", "--initial-branch=3.x")
    (seed / "index.php").write_text("<?php echo 'v1';\n")
    (seed / "admin").mkdir()
    (seed / "system").mkdir()
    (seed / "admin/index.php").write_text("<?php // admin\n")
    (seed / "system/startup.php").write_text("<?php // startup\n")
    git(seed, "add", ".")
    git(seed, "commit", "-m", "Initial OpenCart fixture")
    git(seed, "remote", "add", "origin", "file://" + str(remote))
    git(seed, "push", "-u", "origin", "3.x")

    modules = ["Configuration.php", "GitDiagnostics.php", "GitDeployer.php", "WebApplication.php"]
    library = base / "web-test-library.php"
    library.write_text("<?php\n" + "\n".join((project / "src" / module).read_text()[6:] for module in modules))

    def php_string(value):
        return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"

    router = base / "web-git-router.php"
    router.write_text("<?php\n$_SERVER['HTTPS'] = 'on';\nrequire " + php_string(library) + ";\n" +
                      "$root = " + php_string(shop) + ";\n$deployer = " + php_string(name) + ";\n" +
                      "$service = new \\OcDeployer\\GitDeployer($root, getenv('OC_DEPLOYER_STATE_DIR'), true, " +
                      php_string('file://' + str(remote)) + ", $deployer);\n" +
                      "\\OcDeployer\\WebApplication::run($root, $root . '/' . $deployer, $service);\n")
    server_env = dict(env, OC_DEPLOYER_STATE_DIR=str(state), OC_DEPLOYER_PASSWORD="web-cycle-password")
    server, port = start_server(shop, router, server_env, php_command, php_options)

    def request(method, path, body=None, cookie=None):
        headers = {"Authorization": "Basic " + base64.b64encode(b"deployer:web-cycle-password").decode()}
        if body is not None:
            headers["Content-Type"] = "application/x-www-form-urlencoded"
        if cookie is not None:
            headers["Cookie"] = cookie
        connection = http.client.HTTPConnection("127.0.0.1", port, timeout=15)
        connection.request(method, path, body=body, headers=headers)
        response = connection.getresponse()
        result = response.status, response.read().decode(), response.getheaders()
        connection.close()
        return result

    try:
        cookie = None
        for _ in range(100):
            try:
                status, html, headers = request("GET", "/" + name)
                break
            except ConnectionRefusedError:
                time.sleep(0.03)
        else:
            raise RuntimeError("HTTP Git integration server did not start.")
        require(status == 200 and "Operations" in html, "HTTP Git operation page did not load")
        cookie = next(value for key, value in headers if key.lower() == "set-cookie").split(";", 1)[0]
        token = re.search(r'name="csrf" value="([a-f0-9]+)"', html).group(1)
        status, html, headers = request("POST", "/" + name,
                                        urlencode({"action": "install", "confirm": "yes", "csrf": token}), cookie)
        require(status == 200 and "PASS Installed OpenCart 3.x" in html,
                "HTTP in-place install failed: " + html[-500:])
        require(hashlib.sha256((shop / name).read_bytes()).digest() == hashlib.sha256(artifact.read_bytes()).digest(),
                "HTTP install changed the deployer basename or contents")
        (shop / "config.php").write_text("<?php // shop config\n")
        user_files = {
            "admin/config.php": "<?php // admin config\n",
            "system/storage/modification/vendor-module.php": "<?php // vendor module\n",
            "catalog/controller/extension/payment/vendor.php": "<?php // payment extension\n",
            "catalog/view/theme/custom/template/extension/module/vendor.twig": "{{ custom theme }}",
            "image/catalog/operator-image.png": "image bytes",
        }

        for relative, content in user_files.items():
            path = shop / relative
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(content)
            path.chmod(0o640)

        (seed / "index.php").write_text("<?php echo 'v2';\n")
        git(seed, "add", "index.php")
        git(seed, "commit", "-m", "Advance OpenCart fixture")
        git(seed, "push", "origin", "3.x")
        status, html, headers = request("GET", "/" + name + "?view=check&target=3.x", cookie=cookie)
        require(status == 200 and "Local target commit" in html, "Web Check target did not inspect the local branch")
        cookie = next(value for key, value in headers if key.lower() == "set-cookie").split(";", 1)[0]
        token = re.search(r'name="csrf" value="([a-f0-9]+)"', html).group(1)
        status, html, headers = request("POST", "/" + name,
                                        urlencode({"action": "update", "confirm": "yes", "csrf": token}), cookie)
        require(status == 200 and "PASS Updated 3.x" in html, "HTTP update failed: " + html[-500:])
        cookie = next(value for key, value in headers if key.lower() == "set-cookie").split(";", 1)[0]
        status, html, headers = request("GET", "/" + name + "?view=backups", cookie=cookie)
        backup = re.search(r'name="backup_id" value="([A-Za-z0-9._-]+)"', html)
        require(status == 200 and backup is not None, "HTTP Backups did not list the update bundle")
        cookie = next(value for key, value in headers if key.lower() == "set-cookie").split(";", 1)[0]
        token = re.search(r'name="csrf" value="([a-f0-9]+)"', html).group(1)
        status, html, headers = request("POST", "/" + name,
                                        urlencode({"action": "rollback", "backup_id": backup.group(1),
                                                   "confirm": "yes", "csrf": token}), cookie)
        require(status == 200 and "PASS Rolled back 3.x" in html, "HTTP rollback failed: " + html[-500:])
        cookie = next(value for key, value in headers if key.lower() == "set-cookie").split(";", 1)[0]
        token = re.search(r'name="csrf" value="([a-f0-9]+)"', html).group(1)
        status, html, _ = request("POST", "/" + name,
                                  urlencode({"action": "update", "confirm": "yes", "csrf": token}), cookie)
        require(status == 200 and "PASS Updated 3.x" in html,
                "HTTP install → update → backups → rollback → update failed: " + html[-500:])

        for relative, content in user_files.items():
            path = shop / relative
            require(path.read_text() == content and (path.stat().st_mode & 0o777) == 0o640,
                    "HTTP Git operations changed user data: " + relative)
        require((shop / "config.php").read_text() == "<?php // shop config\n", "HTTP update changed shop config")
        require(hashlib.sha256((shop / name).read_bytes()).digest() == hashlib.sha256(artifact.read_bytes()).digest(),
                "HTTP Git operations changed the arbitrary deployer file")
    finally:
        server.terminate()


def check_state_guards(artifact, base, php_command):
    document_root = base / "nested-document-root"
    shop = document_root / "shop"
    document_root.mkdir()
    shop.mkdir()
    installed = shop / artifact.name
    shutil.copy(artifact, installed)
    router = shop / "router.php"
    router.write_text("<?php $_SERVER['HTTPS'] = 'on'; require " + repr(str(installed)) + ";\n")
    external_config = base / "unused-config.php"
    external_config.write_text("<?php return ['invalid' => true];\n")
    outside_install = base / "new-shops"
    outside_install.mkdir()

    def verify_state(state_path):
        server_env = dict(env, OC_DEPLOYER_STATE_DIR=str(state_path))
        server, port = start_server(document_root, router, server_env, php_command)
        connection = None

        try:
            for _ in range(100):
                connection = http.client.HTTPConnection("127.0.0.1", port, timeout=3)
                try:
                    connection.request("GET", "/shop/" + artifact.name)
                    response = connection.getresponse()
                    html = response.read().decode()
                    break
                except ConnectionRefusedError:
                    connection.close()
                    connection = None
                    time.sleep(0.03)
            else:
                raise RuntimeError("State security test server did not start.")
            require(response.status == 400 and "outside the shop and HTTP document root" in html,
                    "Unsafe state directory was accepted by the web deployer")
        finally:
            if connection is not None:
                connection.close()
            server.terminate()

    visible = document_root / "state"
    visible.mkdir(mode=0o700)
    (visible / "operation.json").write_text('{"secret":"must not be web-accessible"}')
    verify_state(visible)

    public = base / "world-state"
    public.mkdir(mode=0o700)
    os.chmod(public, 0o777)
    verify_state(public)

    invalid_cli_state = base / "cli-world-state"
    invalid_cli_state.mkdir(mode=0o700)
    os.chmod(invalid_cli_state, 0o777)
    result = run(artifact, "backups", cwd=shop, check=False,
                 process_env=dict(env, OC_DEPLOYER_STATE_DIR=str(invalid_cli_state)))
    require(result.returncode == 1 and "private directory" in result.stderr,
            "CLI accepted a group/other-accessible state directory")


with tempfile.TemporaryDirectory(prefix="deployer-test-") as temporary:
    base = Path(temporary)
    root = base / "public"
    root.mkdir()
    source_files = [*(project / "src").glob("*.php"), project / "tools/build.php", project / "tests/deployer.php"]
    for source in source_files:
        run("-l", source)
    run(project / "tools/build.php")
    artifact = project / "dist/oc.deployer.php"
    digest = hashlib.sha256(artifact.read_bytes()).digest()
    run(project / "tools/build.php")
    require(hashlib.sha256(artifact.read_bytes()).digest() == digest, "Build is not reproducible")
    deployed = root / "oc.deployer.php"
    shutil.copy(artifact, deployed)
    random_name = root / "deployer_random_fixture.php"
    shutil.copy(artifact, random_name)
    require("Usage: php deployer_random_fixture.php" in run(random_name, "--help", cwd=root).stdout,
            "Deployer help did not use an arbitrary filename")
    require("Usage: php oc.deployer.php" in run(deployed, "--help", cwd=root).stdout, "CLI help failed")
    require("No verified code backups" in run(deployed, "backups", cwd=root).stdout,
            "CLI backups required an external configuration file")
    (root / "update.config.php").write_text("<?php throw new RuntimeException('must not be loaded');\n")
    external_config = base / "invalid-external-config.php"
    external_config.write_text("<?php throw new RuntimeException('must not be loaded');\n")
    cli_config_env = dict(env, OC_DEPLOYER_CONFIG=str(external_config))
    require("No verified code backups" in run(deployed, "backups", cwd=root, process_env=cli_config_env).stdout,
            "CLI unexpectedly loaded an external PHP configuration file")
    check_http(root, php)
    check_web(random_name, root, base, php)
    check_web_git_cycle(artifact, base, php, php_options)
    check_state_guards(artifact, base, php)
    exercise(php, deployed, base)
    deployer_command = [php, "-n"]

    if run("-r", "exit(extension_loaded('json') ? 0 : 1);", check=False).returncode:
        deployer_command.extend(["-d", "extension=" + env.get("DEPLOYER_TEST_JSON_EXTENSION", "json")])

    deployer = subprocess.run([*deployer_command, project / "tests/deployer.php", artifact], env=env,
                             capture_output=True, text=True)
    require(deployer.returncode == 0, deployer.stdout + deployer.stderr)
    print("PASS", run("-r", "echo PHP_VERSION;").stdout,
          "artifact build, CLI, HTTPS web, optional Basic auth, stateless CSRF, private state and Git update/rollback")
