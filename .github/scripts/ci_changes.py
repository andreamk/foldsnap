"""Select CI checks from the paths changed by a push or the tested PR merge."""

import os
import subprocess

ALL = {"php", "phpunit", "js", "distribution", "format_php", "format_js"}


def checks(path):
    if path == "README.md":
        return set()
    if path.endswith(".php"):
        result = {"php", "phpunit", "format_php"}
        if not path.startswith(("tests/", "tools/")) or path == "tools/deploy.php":
            result.add("distribution")
        return result
    if path.startswith(("tests/Unit/", "tests/Feature/", "tests/TestsUtils/", "tests/fixtures/")):
        return {"phpunit"}
    if path.startswith("assets/css/"):
        return {"js", "distribution", "format_js"}
    if path.startswith(("assets/images/", "languages/")) or path in {"LICENSE.txt", "readme.txt"}:
        return {"distribution"}
    if path.startswith("views/js/") and "/__tests__/" not in path:
        # Imports change the WordPress asset manifests loaded by the PHP controllers.
        return {"js", "distribution", "phpunit", "format_js"}
    if path.startswith(("tests/", "views/js/")) and path.endswith((".js", ".jsx", ".cjs")):
        return {"js", "format_js"}
    if path in {
        "tools/eslint.config.cjs", "tools/jest.config.js",
        "tools/prettier.config.cjs", "tools/stylelint.config.cjs",
    }:
        return {"js", "format_js"}
    if path.startswith(("tools/phpunit", "tools/extra-composer/phpunit/")):
        return {"php", "phpunit"}
    if path.startswith(("tools/phpstan/", "tools/ruleset", "tools/extra-composer/code-analysis/")):
        return {"php", "format_php"}
    if path.startswith("tools/") and path.endswith(".sh"):
        result = {"php", "phpunit"}
        if path == "tools/check-distribution.sh":
            result.add("distribution")
        return result
    # CI, build configuration, root manifests and new file types get the full suite.
    return ALL


def changed_checks():
    event = os.environ["GITHUB_EVENT_NAME"]
    if event == "workflow_dispatch":
        return ALL
    base = "HEAD^1" if event == "pull_request" else os.environ["BEFORE_SHA"]
    if not base or base == "0" * 40:
        return ALL
    diff = subprocess.run(
        ["git", "diff", "--no-renames", "--name-only", "-z", base, "HEAD", "--"],
        stdout=subprocess.PIPE, check=False,
    )
    if diff.returncode:
        return ALL
    selected = set()
    for path in diff.stdout.split(b"\0"):
        if path:
            name = os.fsdecode(path)
            selected.update(checks(name))
            # The PHP enqueue code reads the packaged stylesheet paths on disk.
            if name.startswith("assets/css/") and not os.path.exists(name):
                selected.add("phpunit")
    return selected


if __name__ == "__main__":
    selected = changed_checks()
    print("Selected checks:", ", ".join(sorted(selected)) or "none")
    with open(os.environ["GITHUB_OUTPUT"], "a", encoding="utf-8") as output:
        for name in sorted(ALL):
            print(f"{name}={str(name in selected).lower()}", file=output)
