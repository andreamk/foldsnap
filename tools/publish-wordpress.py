#!/usr/bin/env python3
"""Publish a GitHub release of FoldSnap to the WordPress.org plugin directory."""

import getpass
import hashlib
import json
import re
import shutil
import stat
import subprocess
import sys
import tempfile
import warnings
import xml.etree.ElementTree as ET
from pathlib import Path
from zipfile import ZipFile, BadZipFile

REPO = "andreamk/foldsnap"
SVN_URL = "https://plugins.svn.wordpress.org/foldsnap"
SVN_USER = "andreamk"
VERSION = re.compile(r"(?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*)){2}")


def run(*args, **kwargs):
    return subprocess.run(args, check=True, text=True, **kwargs)


def version_key(value):
    if not VERSION.fullmatch(value):
        raise ValueError(f"Expected a FoldSnap version in X.Y.Z format, got {value!r}.")
    return tuple(map(int, value.split(".")))


def field(path, pattern):
    matches = re.findall(pattern, path.read_text(encoding="utf-8"), re.MULTILINE)
    if len(matches) != 1:
        raise ValueError(f"Missing or ambiguous version in {path.name}.")
    return matches[0].strip()


def download(version, work):
    tag = f"v{version}"
    package = f"foldsnap-{version}.zip"
    release = json.loads(run("gh", "release", "view", tag, "--repo", REPO, "--json",
                             "tagName,isDraft,isPrerelease", stdout=subprocess.PIPE).stdout)
    if release["tagName"] != tag or release["isDraft"] or release["isPrerelease"]:
        raise ValueError(f"{tag} must be a published, stable GitHub release.")
    run("gh", "release", "download", tag, "--repo", REPO, "--dir", work,
        "--pattern", package, "--pattern", package + ".sha256")
    archive = work / package
    digest = hashlib.sha256(archive.read_bytes()).hexdigest()
    if (work / (package + ".sha256")).read_text().split() != [digest, package]:
        raise ValueError(f"Checksum mismatch for {package}.")
    with ZipFile(archive) as files:
        names = set()
        for item in files.infolist():
            parts = item.filename.rstrip("/").split("/")
            if (parts[0] != "foldsnap" or item.filename in names
                    or any(p.lower() in {"", ".", "..", ".svn", ".git"} or "\\" in p for p in parts)
                    or stat.S_ISLNK(item.external_attr >> 16)):
                raise ValueError(f"Invalid ZIP entry: {item.filename!r}")
            names.add(item.filename)
            files.extract(item, work)
    plugin = work / "foldsnap"
    if (field(plugin / "foldsnap.php", r"^[ \t]*\*[ \t]*Version:[ \t]*(.+)$") != version
            or stable_tag(plugin) != version):
        raise ValueError(f"The plugin header and Stable tag must both equal {version}.")

    source = work / "source"
    run("git", "-c", "advice.detachedHead=false", "clone", "--quiet", "--depth=1",
        "--branch", tag, f"https://github.com/{REPO}.git", source)
    assets = source / "wordpress-org"
    if not assets.is_dir() or assets.is_symlink():
        raise ValueError(f"Missing wordpress-org directory in {tag}.")
    return plugin, assets


def directory_asset_files(source):
    for asset in source.iterdir():
        if asset.name == "blueprints" and asset.is_dir() and not asset.is_symlink():
            blueprint = asset / "blueprint.json"
            if set(asset.iterdir()) != {blueprint}:
                raise ValueError("Expected only blueprints/blueprint.json in WordPress.org assets.")
            asset = blueprint
        if asset.is_symlink() or not asset.is_file():
            raise ValueError(f"Unexpected WordPress.org asset: {asset.relative_to(source)}")
        yield asset.relative_to(source)


def stable_tag(directory):
    return field(directory / "readme.txt", r"^Stable tag:[ \t]*(.+)$")


def stage_tree(svn, directory):
    # rsync removes obsolete files on disk. Schedule their SVN deletions too.
    changes = ET.fromstring(svn("status", "--xml", directory, stdout=subprocess.PIPE).stdout)
    for entry in changes.findall(".//entry"):
        status = entry.find("wc-status").get("item")
        if status == "missing":
            svn("delete", "--force", "--", entry.get("path") + "@")
        elif status == "obstructed":
            raise ValueError(f"Obstructed SVN path: {entry.get('path')}")
    svn("add", "--force", "--no-ignore", "--quiet", directory)


def prepare(version, work, svn):
    requested = version_key(version)
    wc = work / "svn"
    svn("checkout", "--quiet", "--depth", "immediates", SVN_URL, wc)
    revision = svn("info", "--show-item", "revision", wc, stdout=subprocess.PIPE).stdout.strip()
    trunk, tags, assets = (wc / name for name in ("trunk", "tags", "assets"))
    svn("update", "--quiet", "-r", revision, "--set-depth", "infinity", trunk)
    if not trunk.is_dir():
        raise ValueError("Missing SVN trunk.")
    versions = []
    if (trunk / "readme.txt").is_file():
        versions.append(stable_tag(trunk))
        version_key(versions[0])
    print("WordPress.org Stable tag:", versions[0] if versions else "(none)")
    if any(trunk.iterdir()):
        staged = field(trunk / "foldsnap.php", r"^[ \t]*\*[ \t]*Version:[ \t]*(.+)$")
        if staged != version and staged not in versions:
            raise ValueError(f"Trunk already contains an unfinished release of {staged}.")
    if tags.is_dir():
        listing = ET.fromstring(svn("list", "--xml", "-r", revision, f"{SVN_URL}/tags",
                                    stdout=subprocess.PIPE).stdout)
        versions.extend(entry.text for entry in listing.findall(".//entry/name"))
    if versions:
        latest = max(versions, key=version_key)
        if requested <= version_key(latest):
            raise ValueError(f"Requested {version}. WordPress.org already contains {latest}.")

    plugin, directory_assets = download(version, work)
    asset_files = list(directory_asset_files(directory_assets))
    run("rsync", "-a", "--checksum", "--delete", "--exclude=.svn", "--exclude=/readme.txt",
        f"{plugin}/", f"{trunk}/")
    stage_tree(svn, trunk)
    svn("status", trunk)
    if tags.is_dir() and svn("status", tags, stdout=subprocess.PIPE).stdout:
        raise ValueError("Unexpected changes under SVN tags.")
    if assets.is_dir():
        svn("update", "--quiet", "-r", revision, "--set-depth", "infinity", assets)
    else:
        svn("mkdir", assets)
    # Other directory artwork may be maintained separately on WordPress.org.
    for old in assets.glob("screenshot-*"):
        if old.is_file() and not (directory_assets / old.name).exists():
            svn("delete", "--", str(old) + "@")
    for relative in asset_files:
        destination = assets / relative
        if assets.is_symlink() or destination.parent.is_symlink() or destination.is_symlink():
            raise ValueError(f"Unexpected SVN asset symlink: {relative}")
        destination.parent.mkdir(exist_ok=True)
        shutil.copyfile(directory_assets / relative, destination)
    stage_tree(svn, assets)
    return wc


def verify_export(svn, url, destination, plugin, staging=False):
    svn("export", "--quiet", url, destination)
    exclusions = ["--exclude=/readme.txt"] if staging else []
    differences = run("rsync", "--recursive", "--links", "--checksum", "--dry-run",
                      "--itemize-changes", "--delete", *exclusions, f"{plugin}/",
                      f"{destination}/", stdout=subprocess.PIPE).stdout
    if differences:
        raise ValueError(f"SVN export differs from the release ZIP at {url}:\n{differences}")


def publish(version, wc, svn, password):
    work = wc.parent
    plugin = work / "foldsnap"
    trunk = wc / "trunk"
    trunk_url = f"{SVN_URL}/trunk"
    tag_url = f"{SVN_URL}/tags/{version}"

    def write(*args):
        svn(*args, "--username", SVN_USER, "--password-from-stdin", input=password + "\n")

    write("commit", trunk, wc / "assets", "-m", f"Staging version {version}")
    verify_export(svn, trunk_url, work / "trunk-check", plugin, staging=True)

    readme = trunk / "readme.txt"
    shutil.copyfile(plugin / "readme.txt", readme)
    svn("add", "--force", "--quiet", readme)
    write("commit", readme, "-m", f"Version {version}")

    revision = svn("info", "--show-item", "revision", readme, stdout=subprocess.PIPE).stdout.strip()
    write("copy", "--parents", f"{trunk_url}@{revision}", tag_url, "-m", f"Tag version {version}")
    verify_export(svn, tag_url, work / "tag-check", plugin)


def main():
    if not sys.stdin.isatty():
        raise ValueError("Run this command interactively in a terminal.")
    version = input("FoldSnap version to publish (X.Y.Z): ").strip()
    version_key(version)
    with tempfile.TemporaryDirectory(prefix="foldsnap-wporg-") as tmp:
        work = Path(tmp)
        config = work / "config"
        config.mkdir()

        def svn(*args, **kwargs):
            return run("svn", "--config-dir", config, "--non-interactive", "--no-auth-cache",
                       *args, **kwargs)

        wc = prepare(version, work, svn)
        print(f"Ready to publish {REPO} v{version} to {SVN_URL} (trunk, tags/{version}, assets).")
        with warnings.catch_warnings():
            warnings.simplefilter("error", getpass.GetPassWarning)
            password = getpass.getpass(f"SVN password for {SVN_USER} to publish (Ctrl-C to cancel): ")
        if not password:
            raise ValueError("Empty SVN password. Publication cancelled.")
        publish(version, wc, svn, password)
        print(f"Committed FoldSnap {version} to WordPress.org SVN.")


if __name__ == "__main__":
    try:
        main()
    except (KeyboardInterrupt, EOFError):
        sys.exit("\nPublication cancelled.")
    except (OSError, ValueError, RuntimeError, BadZipFile, ET.ParseError, getpass.GetPassWarning,
            subprocess.CalledProcessError) as error:
        sys.exit(str(error))
