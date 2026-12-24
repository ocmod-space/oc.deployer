"""Exercise the standalone deployer against disposable local Git fixtures."""
import base64
import hashlib
import http.client
import json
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

project = Path(__file__).resolve().parents[1]
php = sys.argv[1] if len(sys.argv) > 1 else "php"
env = os.environ.copy()
for setting in ("OC_DEPLOYER_CONFIG", "OC_DEPLOYER_STATE_DIR", "OC_DEPLOYER_PASSWORD", "OC_UPDATER_PASSWORD"):
    env.pop(setting, None)


def run(*arguments, cwd=None, check=True, process_env=None):
    return subprocess.run([php, "-n", *arguments], cwd=cwd, env=process_env or env, check=check,
                          text=True, capture_output=True)


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def update_form(html):
    match = re.search(
        r'<form method="post">.*?<input type="hidden" name="action" value="update">.*?</form>', html, re.DOTALL
    )
    return match.group(0) if match is not None else ''


def restore_form(html, tag):
    match = re.search(
        r'<form method="post"><input type="hidden" name="csrf" value="[^"]+">'
        r'<input type="hidden" name="action" value="restore">'
        r'<input type="hidden" name="tag" value="' + re.escape(tag) + r'">.*?</form>',
        html,
        re.DOTALL,
    )
    return match.group(0) if match is not None else ''


def start_server(root, router, server_env, php_command, extra_options=()):
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 0))
        port = probe.getsockname()[1]
    command = [php_command, "-n", *extra_options, "-S", f"127.0.0.1:{port}", "-t", str(root)]

    if router is not None:
        command.append(str(router))

    return subprocess.Popen(command, cwd=root, env=server_env, stderr=subprocess.PIPE), port


def request(port, method, path, body=None, cookie=None, password=None):
    headers = {}
    if body is not None:
        headers["Content-Type"] = "application/x-www-form-urlencoded"
    if cookie is not None:
        headers["Cookie"] = cookie
    if password is not None:
        headers["Authorization"] = "Basic " + base64.b64encode(("deployer:" + password).encode()).decode()
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=15)
    connection.request(method, path, body=body, headers=headers)
    response = connection.getresponse()
    result = response.status, response.read().decode(), response.getheaders()
    connection.close()
    return result


def wait_request(port, method, path, body=None, cookie=None, password=None):
    for _ in range(100):
        try:
            return request(port, method, path, body, cookie, password)
        except ConnectionRefusedError:
            time.sleep(0.03)

    raise RuntimeError("Disposable PHP web server did not start.")


def make_source(base, name):
    remote = base / (name + ".git")
    seed = base / (name + "-seed")
    remote.mkdir()
    seed.mkdir()
    git_env = dict(env, GIT_CONFIG_NOSYSTEM="1", GIT_CONFIG_GLOBAL="/dev/null", GIT_AUTHOR_NAME="Fixture",
                   GIT_COMMITTER_NAME="Fixture", GIT_AUTHOR_EMAIL="fixture@example.invalid",
                   GIT_COMMITTER_EMAIL="fixture@example.invalid")

    def git(directory, *arguments):
        result = subprocess.run(["git", *arguments], cwd=directory, env=git_env, capture_output=True, text=True)
        require(result.returncode == 0, "Source fixture Git failed: " + result.stderr)
        return result.stdout.strip()

    git(base, "init", "--bare", "--initial-branch=3.x", str(remote))
    git(seed, "init", "--initial-branch=3.x")
    (seed / "admin").mkdir()
    (seed / "catalog/controller/common").mkdir(parents=True)
    (seed / "system").mkdir()
    (seed / "install").mkdir()
    (seed / ".gitignore").write_text(".runtime/\n")
    (seed / "index.php").write_text("<?php define('VERSION', '3.0.3.8'); echo 'v1';\n")
    (seed / "admin/index.php").write_text("<?php // admin\n")
    (seed / "catalog/controller/common/home.php").write_text("<?php // home\n")
    (seed / "system/startup.php").write_text("<?php // core v1\n")
    (seed / "install/index.php").write_text("<?php // installer v1\n")
    git(seed, "add", ".")
    git(seed, "commit", "-m", "OpenCart source v1")
    git(seed, "remote", "add", "origin", "file://" + str(remote))
    git(seed, "push", "-u", "origin", "3.x")
    return remote, seed, git


def run_web_cycle(artifact, base, php_command, php_options):
    remote, seed, git = make_source(base, "web-source")
    shop = base / "web-shop"
    state = base / "web-state"
    shop.mkdir(mode=0o700)
    state.mkdir(mode=0o700)
    name = "deployer_random_fixture.php"
    shutil.copy(artifact, shop / name)
    modules = ["Configuration.php", "GitDiagnostics.php", "GitDeployer.php", "WebApplication.php"]
    library = base / "web-library.php"
    library.write_text("<?php\n" + "\n".join((project / "src" / module).read_text()[6:] for module in modules))
    router = base / "web-router.php"
    router.write_text("<?php\n$_SERVER['HTTPS'] = 'on';\nrequire " + repr(str(library)) + ";\n" +
                      "$root = " + repr(str(shop)) + ";\n$deployer = " + repr(name) + ";\n" +
                      "$service = new \\OcDeployer\\GitDeployer($root, getenv('OC_DEPLOYER_STATE_DIR'), true, " +
                      repr("file://" + str(remote)) + ", $deployer);\n" +
                      "\\OcDeployer\\WebApplication::run($root, $root . '/' . $deployer, $service);\n")
    server_env = dict(env, OC_DEPLOYER_STATE_DIR=str(state), OC_DEPLOYER_PASSWORD="web-cycle-password")
    server, port = start_server(shop, router, server_env, php_command, php_options)

    try:
        status, html, headers = wait_request(port, "GET", "/" + name, password="web-cycle-password")
        require(status == 200 and "Shop status" in html, "Web interface did not load the new snapshot workflow")
        require("Source revision unknown" in html, "Shop without a source record did not show an unknown source revision")
        require('Source revision unknown\n<span class="pass">PASS PHP' in html,
                "Source status was not separated from the following diagnostics line")
        require("Install latest OpenCart here" in html and "Attach current shop" not in html,
                "Directory without OpenCart did not show only Install")
        require("Update shop files from GitHub" not in html and "Backups &amp; Restore" not in html and
                "Reinstall OpenCart" not in html,
                "Unattached shop showed attached-only operations")
        require("<nav" not in html, "Web interface still contains tab navigation")
        cookie = next(value for key, value in headers if key.lower() == "set-cookie").split(";", 1)[0]
        token = re.search(r'name="csrf" value="([a-f0-9]+)"', html).group(1)

        def post(data):
            nonlocal cookie, token
            data.setdefault("confirm", "yes")
            data.update({"csrf": token})
            result_status, result_html, result_headers = request(
                port, "POST", "/" + name, urlencode(data), cookie, "web-cycle-password"
            )
            cookie_header = next((value for key, value in result_headers if key.lower() == "set-cookie"), None)

            if cookie_header is not None:
                cookie = cookie_header.split(";", 1)[0]

            token_match = re.search(r'name="csrf" value="([a-f0-9]+)"', result_html)

            if token_match is not None:
                token = token_match.group(1)

            return result_status, result_html

        status, html = post({"action": "install"})
        require(status == 200 and "PASS Installed OpenCart 3.x" in html, "Web Install failed: " + html[-400:])
        require("PASS Up to date" in html, "Install did not save its applied source SHA")
        form = update_form(html)
        require(form.count("disabled") == 2,
                "Update button and confirmation checkbox were not disabled when the shop was up to date")
        version_metadata = json.loads((shop / "version.json").read_text())
        require(version_metadata == {
            "version": "3.0.3.8", "repository": "ocmod-space/opencart", "branch": "3.x",
            "commit": git(seed, "rev-parse", "HEAD"),
        }, "Install wrote incorrect version.json metadata")
        require(git(shop, "ls-files", "version.json") == "", "Install tracked version.json")
        require("Update shop files from GitHub" in html and "Save local backup" in html and
                "Backups &amp; Restore" in html and "Reinstall OpenCart" in html,
                "Install did not switch to the attached-shop interface")
        require('class="reinstall"' in html and "Type REINSTALL to confirm" in html and
                "class=\"danger\"" in html,
                "Reinstall warning and exact confirmation are not visually marked")
        require("Install latest OpenCart here" not in html and "Attach current shop" not in html,
                "Attached shop still showed Install and Attach")
        version_file = shop / "version.json"
        version_bytes = version_file.read_bytes()
        version_file.unlink()
        status, unknown_html, _ = request(port, "GET", "/" + name, cookie=cookie, password="web-cycle-password")
        version_file.write_bytes(version_bytes)
        require(status == 200 and "Source revision unknown" in unknown_html and
                update_form(unknown_html).count("disabled") == 0,
                "Update controls were not active when the source revision was unknown")
        offline_remote = remote.with_name(remote.name + "-offline")
        remote.rename(offline_remote)

        try:
            status, unavailable_html, _ = request(port, "GET", "/" + name, cookie=cookie,
                                                   password="web-cycle-password")
        finally:
            offline_remote.rename(remote)

        require(status == 200 and "Unable to check for updates" in unavailable_html and
                update_form(unavailable_html).count("disabled") == 0,
                "Update retry was not available while the source repository was unreachable")
        require((shop / "install/index.php").is_file(), "Web Install did not include install/")
        (shop / "install/index.php").unlink()
        (shop / "install").rmdir()
        git(shop, "add", "--force", name)
        git(shop, "commit", "-m", "Track active deployer before backup")
        git(shop, "tag", "active-deployer-before-backup")
        (shop / "config.php").write_text("<?php // user configuration\n")
        (shop / "changed<file>.txt").write_text("local change")
        (shop / "system/startup.php").write_text("<?php // locally modified core\n")
        (shop / "admin/index.php").unlink()
        (shop / "system/storage/modification").mkdir(parents=True)
        (shop / "system/storage/modification/module.php").write_text("module before update")
        git(shop, "add", "--force", "system/storage/modification/module.php")
        (shop / ".runtime").mkdir()
        (shop / ".runtime/cache.bin").write_text("ignored cache before update")
        status, html, _ = request(port, "GET", "/" + name, cookie=cookie, password="web-cycle-password")
        require(status == 200 and "WARN " in html and "<summary>Show changes</summary>" in html,
                "Web status did not show the collapsed local changes block")
        require("config.php" in html and "system/storage/modification/module.php" in html and
                "changed&lt;file&gt;.txt" in html and "changed<file>.txt" not in html,
                "Local change paths were missing or not escaped in the web interface")
        require(name not in html and "class=\"change-added\">A</span>" in html and
                "class=\"change-modified\">M</span>" in html and
                "class=\"change-deleted\">D</span>" in html and
                ".local-changes ul{list-style:none;padding-left:0}" in html,
                "Active deployer exclusion or local change markers and colors were incorrect")
        status, html = post({"action": "backup", "tag": "before-update"})
        require(status == 200 and "before-update" in html, "Web Backup did not create its user tag: " + html[-500:])
        require((shop / name).is_file() and name not in git(shop, "ls-files"),
                "Backup did not preserve the active deployer while removing it from the index")
        require(name in git(shop, "ls-tree", "-r", "--name-only", "active-deployer-before-backup"),
                "Backup changed the prior snapshot containing the active deployer")
        require(name not in git(shop, "ls-tree", "-r", "--name-only", "HEAD"),
                "Backup snapshot still contains the active deployer")
        current_restore = restore_form(html, "before-update")
        require("Current snapshot" in html and current_restore.count("disabled") == 2,
                "Current snapshot was not marked or its Restore controls were not disabled")
        version_file = shop / "version.json"
        version_bytes = version_file.read_bytes()
        changed_metadata = json.loads(version_bytes)
        changed_metadata["version"] = "3.0.3.7"
        version_file.write_text(json.dumps(changed_metadata) + "\n")
        status, html, _ = request(port, "GET", "/" + name, cookie=cookie, password="web-cycle-password")
        require(status == 200 and "Current snapshot" not in html and
                restore_form(html, "before-update").count("disabled") == 0,
                "Restore was disabled when version.json metadata did not match the snapshot")
        version_file.write_bytes(version_bytes)
        (shop / "single-change.txt").write_text("one")
        status, html, _ = request(port, "GET", "/" + name, cookie=cookie, password="web-cycle-password")
        require(status == 200 and "WARN 1 local file change is not" in html,
                "Single local file change warning used incorrect grammar")
        require("Current snapshot" not in html and restore_form(html, "before-update").count("disabled") == 0,
                "Restore was disabled while local changes were present")
        (shop / "single-change.txt").unlink()
        (seed / "index.php").write_text("<?php define('VERSION', '3.0.3.9'); echo 'v2';\n")
        (seed / "system/startup.php").write_text("<?php // core v2\n")
        git(seed, "add", "index.php", "system/startup.php")
        git(seed, "commit", "-m", "OpenCart source v2")
        git(seed, "push", "origin", "3.x")
        status, html, headers = request(port, "GET", "/" + name, cookie=cookie, password="web-cycle-password")
        require(status == 200 and "WARN Update available" in html,
                "Shop status did not compare the applied source SHA with the latest source")
        require(update_form(html).count("disabled") == 0,
                "Update button or confirmation checkbox was disabled when an update was available")
        cookie_header = next(value for key, value in headers if key.lower() == "set-cookie")
        cookie = cookie_header.split(";", 1)[0]
        token = re.search(r'name="csrf" value="([a-f0-9]+)"', html).group(1)
        status, html = post({"action": "update"})
        require(status == 200 and "PASS Updated shop files from GitHub" in html,
                "Web Update did not overlay the new source: " + html[-400:])
        require("PASS Up to date" in html, "Update did not save its applied source SHA")
        require(update_form(html).count("disabled") == 2,
                "Update button and confirmation checkbox were not disabled after a successful update")
        require((shop / "index.php").read_text() == "<?php define('VERSION', '3.0.3.9'); echo 'v2';\n",
                "Update did not replace core code")
        require((shop / "config.php").read_text() == "<?php // user configuration\n", "Update changed config")
        require((shop / "system/storage/modification/module.php").read_text() == "module before update",
                "Update changed a third-party module")
        require((shop / ".runtime/cache.bin").read_text() == "ignored cache before update",
                "Update changed ignored shop files")
        require(not (shop / "install").exists(), "Update restored the removed install directory")
        (shop / "config.php").write_text("<?php // changed config\n")
        (shop / "new-after-backup.txt").write_text("remove on restore")
        status, html = post({"action": "restore", "tag": "before-update"})
        require(status == 200 and "PASS Restored local shop snapshot before-update" in html,
                "Web Restore failed: " + html[-400:])
        require("WARN Update available" in html, "Restore did not restore the source SHA of its selected snapshot")
        require(json.loads((shop / "version.json").read_text())["version"] == "3.0.3.8",
                "Restore did not restore the selected snapshot's source metadata")
        require("Update shop files from GitHub" in html and "Backups &amp; Restore" in html,
                "Restore did not retain the attached-shop interface: " + html[-1200:])
        require("Current snapshot" in html and restore_form(html, "before-update").count("disabled") == 2 and
                "active-deployer-before-backup" in git(shop, "tag"),
                "Restore removed a tag or failed to mark the restored current snapshot")
        require((shop / "config.php").read_text() == "<?php // user configuration\n", "Restore did not restore config")
        require(not (shop / "new-after-backup.txt").exists(), "Restore did not restore the selected file set")
        require(not (shop / "install").exists(), "Restore recreated install/")
        require((shop / name).is_file(), "Restore removed the active arbitrary-name deployer")
        require(git(shop, "remote") == "", "Local shop Git history unexpectedly has a remote")
        require(git(remote, "rev-parse", "refs/heads/3.x") == git(seed, "rev-parse", "HEAD"),
                "Shop operations wrote to the GitHub source")

        (shop / "reinstall-me.php").write_text("remove this OpenCart file")
        status, html = post({"action": "reinstall", "confirm": "yes"})
        require(status == 400 and (shop / "reinstall-me.php").is_file(),
                "Reinstall accepted confirmation without the exact REINSTALL text")
        status, html = post({"action": "reinstall", "confirm": "REINSTALL"})
        require(status == 200 and "PASS Reinstalled OpenCart" in html,
                "Web Reinstall failed: " + html[-400:])
        require("PASS Up to date" in html, "Reinstall did not save its applied source SHA")
        require(not (shop / "reinstall-me.php").exists(), "Reinstall did not remove the prior OpenCart file tree")
        require((shop / ".git").is_dir() and (shop / name).is_file(),
                "Reinstall removed local Git history or the active deployer")
        require((shop / "index.php").read_text() == "<?php define('VERSION', '3.0.3.9'); echo 'v2';\n",
                "Reinstall did not install the latest source tree")
        require("Backups &amp; Restore" in html and "Reinstall OpenCart" in html,
                "Reinstall did not retain the Git-connected interface")
    finally:
        server.terminate()

    unattached_shop = base / "web-unattached-opencart"
    unattached_state = base / "web-unattached-state"
    (unattached_shop / "system").mkdir(parents=True)
    (unattached_shop / "catalog/controller/common").mkdir(parents=True)
    (unattached_shop / ".well-known").mkdir()
    unattached_state.mkdir(mode=0o700)
    (unattached_shop / "index.php").write_text("<?php define('VERSION', '3.0.3.7');\n")
    (unattached_shop / "system/startup.php").write_text("<?php // existing shop\n")
    (unattached_shop / "catalog/controller/common/home.php").write_text("<?php // home\n")
    (unattached_shop / "config.php").write_text("<?php // existing config\n")
    (unattached_shop / "local-module.php").write_text("old module\n")
    (unattached_shop / ".well-known/host.txt").write_text("hosting metadata\n")
    (unattached_shop / ".htaccess").write_text("hosting rules\n")
    (unattached_shop / "robots.txt").write_text("hosting robots\n")
    shutil.copy(artifact, unattached_shop / name)
    unattached_router = base / "web-unattached-router.php"
    unattached_router.write_text(
        "<?php\n$_SERVER['HTTPS'] = 'on';\nrequire " + repr(str(library)) + ";\n" +
        "$root = " + repr(str(unattached_shop)) + ";\n$deployer = " + repr(name) + ";\n" +
        "$service = new \\OcDeployer\\GitDeployer($root, getenv('OC_DEPLOYER_STATE_DIR'), true, " +
        repr("file://" + str(remote)) + ", $deployer);\n" +
        "\\OcDeployer\\WebApplication::run($root, $root . '/' . $deployer, $service);\n"
    )
    unattached_env = dict(env, OC_DEPLOYER_STATE_DIR=str(unattached_state), OC_DEPLOYER_PASSWORD="web-cycle-password")
    unattached_server, unattached_port = start_server(unattached_shop, unattached_router, unattached_env, php_command, php_options)

    try:
        status, html, headers = wait_request(unattached_port, "GET", "/" + name, password="web-cycle-password")
        require(status == 200 and "OpenCart 3.0.3.7 detected" in html,
                "Web status did not detect an unattached OpenCart")
        require("Source revision unknown" in html,
                "Unattached OpenCart did not show an unknown source revision")
        require("Attach current shop" in html and "Reinstall OpenCart" in html,
                "OpenCart without Git did not show Attach and Reinstall")
        require("Clean installation" in html and "Permanently removes all shop files and local Git snapshots" in html and
                html.index("Reinstall OpenCart") < html.index("Clean installation"),
                "Clean was not shown in a separate red section after Reinstall")
        require("Install latest OpenCart here" not in html and "Update shop files from GitHub" not in html and
                "Save local backup" not in html and "Backups &amp; Restore" not in html,
                "OpenCart without Git showed operations for another state")
        cookie = next(value for key, value in headers if key.lower() == "set-cookie").split(";", 1)[0]
        token = re.search(r'name="csrf" value="([a-f0-9]+)"', html).group(1)

        def reinstall_request(confirmation):
            nonlocal cookie, token
            status, body, response_headers = request(
                unattached_port, "POST", "/" + name,
                urlencode({"action": "reinstall", "confirm": confirmation, "csrf": token}),
                cookie, "web-cycle-password"
            )
            cookie_header = next((value for key, value in response_headers if key.lower() == "set-cookie"), None)

            if cookie_header is not None:
                cookie = cookie_header.split(";", 1)[0]

            match = re.search(r'name="csrf" value="([a-f0-9]+)"', body)

            if match is not None:
                token = match.group(1)

            return status, body

        status, html = reinstall_request("yes")
        require(status == 400 and not (unattached_shop / ".git").exists() and
                (unattached_shop / "local-module.php").is_file(),
                "Reinstall without exact confirmation changed an unattached OpenCart shop")
        status, html = reinstall_request("REINSTALL")
        require(status == 200 and "PASS Reinstalled OpenCart" in html,
                "Reinstall of an OpenCart shop without Git failed: " + html[-400:])
        require("PASS Up to date" in html, "Reinstall without prior Git did not save its applied source SHA")
        require((unattached_shop / ".git").is_dir() and not (unattached_shop / "local-module.php").exists(),
                "Reinstall did not initialize local snapshots or clear old shop files")
        require((unattached_shop / ".well-known/host.txt").read_text() == "hosting metadata\n" and
                (unattached_shop / ".htaccess").read_text() == "hosting rules\n" and
                (unattached_shop / "robots.txt").read_text() == "hosting robots\n",
                "Reinstall changed hosting service files")
        backup_match = re.search(r"recovery tag ([^ ]+)\.", html)
        require(backup_match is not None, "Reinstall did not report its automatic backup tag")
        restored = run(unattached_shop / name, "restore", backup_match.group(1), cwd=unattached_shop, check=False,
                       process_env=dict(env, OC_DEPLOYER_STATE_DIR=str(unattached_state)))
        require(restored.returncode == 0, "Automatic Reinstall backup could not be restored: " + restored.stderr)
        require((unattached_shop / "local-module.php").read_text() == "old module\n" and
                (unattached_shop / "config.php").read_text() == "<?php // existing config\n",
                "Automatic Reinstall backup could not restore previous shop files")

        status, html, headers = wait_request(unattached_port, "GET", "/" + name,
                                              password="web-cycle-password")
        require(status == 200 and "Clean installation" in html,
                "Clean was unavailable after Reinstall")
        cookie = next(value for key, value in headers if key.lower() == "set-cookie").split(";", 1)[0]
        token = re.search(r'name="csrf" value="([a-f0-9]+)"', html).group(1)
        status, html, response_headers = request(
            unattached_port, "POST", "/" + name,
            urlencode({"action": "clean", "confirm": "yes", "csrf": token}), cookie, "web-cycle-password"
        )
        require(status == 400 and (unattached_shop / ".git").exists() and
                (unattached_shop / "index.php").is_file(),
                "Clean accepted confirmation other than the exact CLEAN text")
        status, html, _ = request(
            unattached_port, "POST", "/" + name,
            urlencode({"action": "clean", "confirm": "CLEAN", "csrf": token}), cookie, "web-cycle-password"
        )
        require(status == 200 and "PASS Cleaned shop files" in html and
                "Install latest OpenCart here" in html and not (unattached_shop / ".git").exists() and
                (unattached_shop / name).is_file() and (unattached_shop / ".htaccess").is_file() and
                not (unattached_shop / "robots.txt").exists(),
                "Web Clean did not clear the shop or expose Install afterward: " + html[-800:])
    finally:
        unattached_server.terminate()


with tempfile.TemporaryDirectory(prefix="oc-deployer-test-") as temporary:
    base = Path(temporary)
    root = base / "public"
    root.mkdir()
    for source in [*(project / "src").glob("*.php"), project / "tools/build.php", project / "tests/deployer.php"]:
        run("-l", source)

    run(project / "tools/build.php")
    artifact = project / "dist/oc.deployer.php"
    digest = hashlib.sha256(artifact.read_bytes()).digest()
    run(project / "tools/build.php")
    require(hashlib.sha256(artifact.read_bytes()).digest() == digest, "Build is not reproducible")
    deployed = root / "oc.deployer.php"
    shutil.copy(artifact, deployed)
    cli_clean_root = base / "cli-clean-shop"
    cli_clean_state = base / "cli-clean-state"
    cli_clean_storage = base / "cli-clean-storage"
    cli_clean_root.mkdir()
    cli_clean_state.mkdir(mode=0o700)
    cli_clean_storage.mkdir()
    (cli_clean_root / "config.php").write_text("<?php define('DIR_STORAGE', ;\n")
    (cli_clean_root / "shop-file.txt").write_text("remove me")
    (cli_clean_root / ".htaccess").write_text("hosting rules")
    (cli_clean_storage / "user-data.txt").write_text("keep storage")
    clean_deployer = cli_clean_root / "renamed-deployer.php"
    shutil.copy(artifact, clean_deployer)
    subprocess.run(["git", "init", "--initial-branch=main"], cwd=cli_clean_root, check=True,
                   capture_output=True, env=env)
    (cli_clean_root / "tracked.txt").write_text("snapshot")
    subprocess.run(["git", "add", "--all"], cwd=cli_clean_root, check=True, capture_output=True, env=env)
    subprocess.run(["git", "-c", "user.name=Fixture", "-c", "user.email=fixture@example.invalid",
                    "commit", "-m", "Clean fixture"], cwd=cli_clean_root, check=True, capture_output=True, env=env)
    subprocess.run(["git", "tag", "local-snapshot"], cwd=cli_clean_root, check=True, capture_output=True, env=env)
    clean_result = run(clean_deployer, "clean", "--confirm", cwd=cli_clean_root,
                       process_env=dict(env, OC_DEPLOYER_STATE_DIR=str(cli_clean_state)))
    require("PASS Cleaned shop files" in clean_result.stdout and not (cli_clean_root / ".git").exists() and
            not (cli_clean_root / "shop-file.txt").exists() and (cli_clean_root / clean_deployer.name).is_file() and
            (cli_clean_root / ".htaccess").read_text() == "hosting rules" and
            (cli_clean_storage / "user-data.txt").read_text() == "keep storage",
            "CLI Clean did not remove the shop and snapshots while preserving deployer, hosting and storage")
    random_name = root / "deployer_random_fixture.php"
    shutil.copy(artifact, random_name)
    help_text = run(random_name, "--help", cwd=root).stdout
    require("Usage: php deployer_random_fixture.php" in help_text, "Help did not use an arbitrary filename")
    for command in ("attach <tag>", "backup <tag>", "restore <tag>"):
        require(command in help_text, "CLI help omitted " + command)
    require("clean --confirm" in help_text, "CLI help omitted Clean")
    require("rollback" not in help_text and "check --target" not in help_text,
            "CLI help still describes the old remote-history model")
    status_text = run(deployed, "status", cwd=root).stdout
    require("No local shop snapshot exists" in status_text, "Status did not report an unattached shop")
    external_config = base / "unused-config.php"
    external_config.write_text("<?php throw new RuntimeException('must not be loaded');\n")
    require("Unknown or missing command" in run(deployed, "check", cwd=root, check=False).stderr,
            "Removed remote Check command is still available")
    require("outside the shop and HTTP document root" not in status_text,
            "Status unexpectedly depended on external PHP configuration")

    router = root / "secure-router.php"
    router.write_text("<?php $_SERVER['HTTPS'] = 'on'; require " + repr(str(deployed)) + ";\n")
    open_server, open_port = start_server(root, router, env, php)
    try:
        status, html, _ = wait_request(open_port, "GET", "/" + deployed.name)
        require(status == 200 and "No HTTP password is configured" in html, "Open web UI failed")
        require("Shop status" in html and "Install latest OpenCart here" in html,
                "Web UI did not expose Install for a directory without OpenCart")
        require("Attach current shop" not in html and "Reinstall OpenCart" not in html and
                "Update shop files from GitHub" not in html and "Save local backup" not in html and
                "Backups &amp; Restore" not in html and "<nav" not in html,
                "Web UI exposed operations that do not match the detected state")
        require("Rollback" not in html and "Optional target branch" not in html,
                "Web UI still exposes the old rollback/check model")
    finally:
        open_server.terminate()

    protected_env = dict(env, OC_UPDATER_PASSWORD="web-test-password")
    server, port = start_server(root, router, protected_env, php)
    try:
        status, _, headers = wait_request(port, "GET", "/" + deployed.name)
        require(status == 401 and "WWW-Authenticate" in str(headers), "HTTP Basic auth was not enforced")
        status, html, headers = request(port, "GET", "/" + deployed.name, password="web-test-password")
        require(status == 200, "HTTP Basic auth did not allow access")
        cookie = next(value for key, value in headers if key.lower() == "set-cookie").split(";", 1)[0]
        token = re.search(r'name="csrf" value="([a-f0-9]+)"', html).group(1)
        status, html, _ = request(port, "POST", "/" + deployed.name,
                                  urlencode({"action": "update", "confirm": "yes", "csrf": token}),
                                  password="web-test-password")
        require(status == 400 and "request token is invalid" in html,
                "Mutation without CSRF cookie was accepted")
        status, html, _ = request(port, "GET", "/" + deployed.name, cookie=cookie,
                                  password="web-test-password")
        require(status == 200 and "Operations" in html, "Protected web UI failed")
    finally:
        server.terminate()

    php_options = []
    if run("-r", "exit(extension_loaded('json') ? 0 : 1);", check=False).returncode:
        php_options.extend(["-d", "extension=" + env.get("DEPLOYER_TEST_JSON_EXTENSION", "json")])
    run_web_cycle(artifact, base, php, php_options)
    command = [php, "-n"]
    if run("-r", "exit(extension_loaded('json') ? 0 : 1);", check=False).returncode:
        command.extend(["-d", "extension=" + env.get("DEPLOYER_TEST_JSON_EXTENSION", "json")])
    deployer = subprocess.run([*command, project / "tests/deployer.php", artifact], env=env,
                              capture_output=True, text=True)
    require(deployer.returncode == 0, deployer.stdout + deployer.stderr)
    print("PASS", run("-r", "echo PHP_VERSION;").stdout,
          "artifact build, OpenCart detection, Install, Attach, Update, Backup, Restore, Reinstall, Clean and browser workflow")
