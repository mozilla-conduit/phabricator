# This software may be used and distributed according to the terms of the
# GNU General Public License version 2 or any later version.

"""Test-only extension: answer `differentiator`'s Conduit calls with fixtures.

Revision D1 belongs to the local repository (ID 42, callsign LOCAL) and D2 to
another one (callsign OTHER).
"""

from mercurial import extensions

REVISION_REPOSITORIES = {1: "PHID-REPO-local", 2: "PHID-REPO-other"}
REPOSITORIES = [
    {"id": 42, "phid": "PHID-REPO-local", "callsign": "LOCAL"},
    {"id": 7, "phid": "PHID-REPO-other", "callsign": "OTHER"},
]


def call_conduit(method: str, params: dict) -> dict:
    constraints = params.get("constraints", {})

    if method == "differential.revision.search":
        data = [
            {"fields": {"repositoryPHID": REVISION_REPOSITORIES[rev_id]}}
            for rev_id in constraints["ids"]
        ]
    elif method == "diffusion.repository.search":
        data = [
            {"id": repo["id"], "fields": {"callsign": repo["callsign"]}}
            for repo in REPOSITORIES
            if "phids" not in constraints or repo["phid"] in constraints["phids"]
        ]
    else:
        raise AssertionError(f"Unexpected Conduit method: {method}")

    return {"result": {"data": data}}


def extsetup(ui):
    extensions.find(b"differentiator").call_conduit = call_conduit
