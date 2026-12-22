"""Stage 2 integration checks using disposable Git repositories."""
import os
from pathlib import Path
import shutil
import subprocess


def exercise(php, artifact, base):
    shop = base / "shop"
    shop.mkdir()
    deployed = shutil.copy(artifact, shop)
    clean_env = {k: v for k, v in os.environ.items() if not k.startswith("GIT_")}
    clean_env.update(GIT_CONFIG_NOSYSTEM="1", GIT_CONFIG_GLOBAL="/dev/null",
                     GIT_AUTHOR_NAME="Fixture", GIT_COMMITTER_NAME="Fixture",
                     GIT_AUTHOR_EMAIL="fixture@example.invalid", GIT_COMMITTER_EMAIL="fixture@example.invalid")

    def git(*args, check=True):
        return subprocess.run(["git", *args], cwd=shop, env=clean_env, capture_output=True, check=check)

    def snapshot():
        return {p.relative_to(shop): p.read_bytes() for p in shop.rglob("*") if p.is_file()}

    def cli(*args, expected=0, contains=(), extra=None):
        before = snapshot()
        env = dict(clean_env, GIT_DIR="/absent", GIT_WORK_TREE="/", GIT_INDEX_FILE="/absent/index",
                   GIT_CONFIG_COUNT="1", GIT_CONFIG_KEY_0="core.bare", GIT_CONFIG_VALUE_0="true")
        env.update(extra or {})
        result = subprocess.run([php, "-n", deployed, *args], cwd=base, env=env, capture_output=True, text=True)
        output = result.stdout + result.stderr
        if result.returncode != expected or any(part not in output for part in contains):
            raise RuntimeError(f"{args} returned {result.returncode}: {output}")
        if "fixture-secret" in output or snapshot() != before:
            raise RuntimeError("Diagnostics exposed a credential or changed the fixture")

    subprocess.run(["git", "init", "-q", base], check=True, env=clean_env)
    cli("status", contains=["No Git installation"])
    git("init", "-q", "-b", "main")
    cli("status", contains=["(initial)", "main"])
    (shop / ".gitignore").write_text("update.php\ncache/\n")
    (shop / "tracked").write_text("initial")
    git("add", ".")
    git("commit", "-qm", "Initial")
    git("remote", "add", "origin", "https://user:fixture-secret@example.invalid/private")
    cli("check", contains=["PASS No tracked changes", "(URL withheld)"])
    cli("check", "--target", "absent", expected=1, contains=["No approved remote"])
    cli("check", "--target", "--help", expected=2)
    git("switch", "-qc", "candidate")
    (shop / "cache").mkdir()
    (shop / "cache/data").write_text("target")
    git("add", "-f", "cache/data")
    git("commit", "-qm", "Add target")
    git("switch", "-q", "main")
    cli("check", "--target", "candidate", contains=["Local target commit", "No local untracked path collisions"])
    (shop / "cache").mkdir()
    (shop / "cache/data").write_text("local")
    cli("check", "--target", "candidate", expected=1, contains=["collision", "cache/data"])
    tracked = shop / "tracked"
    tracked.unlink()
    tracked.mkdir()
    (tracked / "local").write_text("preserve")
    cli("check", "--target", "HEAD", expected=1, contains=['collision "tracked"'])
    shutil.rmtree(tracked)
    git("restore", "tracked")
    (shop / "tracked").write_text("staged")
    git("add", "tracked")
    (shop / "tracked").write_text("unstaged")
    (shop / "new").write_text("new")
    cli("status", contains=["Index/worktree MM", 'Untracked "new"'])
    git("commit", "-qam", "Local")
    git("branch", "--set-upstream-to=candidate")
    cli("check", contains=["+1 -1"])
    git("switch", "-q", "--detach")
    cli("status", contains=["(detached)"])
    git("switch", "-q", "main")
    git("switch", "-qc", "other")
    (shop / "tracked").write_text("other")
    git("commit", "-qam", "Other")
    git("switch", "-q", "main")
    (shop / "tracked").write_text("main")
    git("commit", "-qam", "Main")
    git("merge", "other", check=False)
    cli("check", expected=1, contains=["MERGE_HEAD", "Index/worktree UU"])

    # Simulate the transport only. Assert exact destination, cwd and restricted environment.
    git("remote", "set-url", "origin", "https://github.com/ocmod-space/opencart.git")
    git("config", "branch.main.remote", "origin")
    git("merge", "--abort")
    wrappers = base / "bin"
    wrappers.mkdir()
    binary = shutil.which("git")
    wrapper = wrappers / "git"
    wrapper.write_text("""#!/bin/sh
case " $* " in
*" ls-remote "*)
    [ "$PWD" = / ] && [ "$GIT_ALLOW_PROTOCOL" = https ] && [ -z "$GIT_DIR" ] || exit 3
    case "$*" in
    *" -- https://github.com/ocmod-space/opencart.git refs/heads/published refs/tags/published"*)
        printf '%040d\\trefs/heads/published\\n' 1
        exit 0 ;;
    esac
    echo fixture-secret >&2
    exit 128 ;;
esac
exec """ + binary + ' "$@"\n')
    wrapper.chmod(0o700)
    env = {"PATH": str(wrappers) + os.pathsep + os.environ["PATH"]}
    cli("check", "--target", "published", contains=["Advertised remote ref", "Collision check incomplete"], extra=env)
    cli("check", "--target", "missing", expected=1, contains=["Cannot resolve"], extra=env)
