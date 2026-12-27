#!/usr/bin/env python3
"""Move the faces of one Recognize user to the vectors of photosieve, one time.

usage: faces.py OLD GROUPS NEW OUT DOUBTS

``move.sh check`` writes OLD and GROUPS. NEW is the ``faces.tsv`` that photosieve
wrote with the named faces of the same user. OUT is the table for ``switch.sql``.
DOUBTS lists the faces that keep their person although similar faces name another
one. The command prints only counts.

A new face takes the group of the old face at the same place. Another face gets a
group only from the person that photosieve found. A face that the user removed
from a person gets no group. Recognize groups the faces without a group.
"""

import base64
import collections
import csv
import json
import struct
import sys
from pathlib import Path

OVERLAP = 0.4
MIN_SIZE = 0.03
MAX_YAW = 50
BOX = ("x", "y", "width", "height")


def read(path):
    """Return the rows of a table with tabs and a header."""
    csv.field_size_limit(1 << 24)
    with Path(path).open(encoding="utf-8", newline="") as table:
        rows = csv.DictReader(table, delimiter="\t", quoting=csv.QUOTE_NONE)
        return [row | {key: float(row[key]) for key in BOX} for row in rows]


def overlap(one, two):
    """Return the shared part of two boxes."""
    sides = [
        min(one[at] + one[size], two[at] + two[size]) - max(one[at], two[at])
        for at, size in (("x", "width"), ("y", "height"))
    ]
    shared = max(sides[0], 0) * max(sides[1], 0)
    both = one["width"] * one["height"] + two["width"] * two["height"] - shared
    return shared / both if both else 0


def pair(old, new):
    """Return the number of the old face per number of a new one, best overlap first."""
    faces = collections.defaultdict(list)
    for at, row in enumerate(old):
        faces[row["file_id"]].append(at)
    found = [
        (overlap(old[a], row), a, b)
        for b, row in enumerate(new)
        for a in faces[row["id"]]
    ]
    pairs, used = {}, set()
    for share, a, b in sorted(found, reverse=True):
        if share > OVERLAP and a not in used and b not in pairs:
            pairs[b] = a
            used.add(a)
    return pairs


def clear(row):
    """Return whether Recognize can use a face without an old one."""
    small = min(row["width"], row["height"]) < MIN_SIZE
    return not small and row["yaw"] != "" and abs(float(row["yaw"])) <= MAX_YAW


def decide(row, before, groups):
    """Return the group and its reason; an empty group is for Recognize."""
    if before and int(before["cluster_id"] or -1) > 0:
        return before["cluster_id"], "place"
    if before and float(before["threshold"] or 0) > 0:
        return "", "removed"
    if row["source"] in {"scene", "alike"} and row["person"] in groups:
        return groups[row["person"]], row["source"]
    return "", "open"


def main(old_path, groups_path, new_path, out_path, doubts_path):
    """Write the new rows and print how many faces each reason has."""
    old, new = read(old_path), read(new_path)
    groups, titles = {}, {}
    with Path(groups_path).open(encoding="utf-8") as table:
        for line in list(table)[1:]:
            group, title = line.rstrip("\n").split("\t", 1)
            titles[group] = title
            groups.setdefault(title, group)
    groups.pop("", None)
    pairs, count, kept = pair(old, new), collections.Counter(), set()
    with (
        Path(out_path).open("w", encoding="utf-8") as out,
        Path(doubts_path).open("w", encoding="utf-8") as doubts,
    ):
        for at, row in enumerate(new):
            before = old[pairs[at]] if at in pairs else None
            group, reason = decide(row, before, groups)
            if row["vector"] == "" or (reason != "place" and not clear(row)):
                continue
            if before:
                kept.add(pairs[at])
            named = titles.get(group, "")
            sure = float(row["sure"] or 0)
            if reason == "place" and named and row["vote"] not in {"", named}:
                count["doubt"] += 1
                doubts.write(f"{row['id']}\t{named}\t{row['vote']}\t{sure:.2f}\n")
            if reason == "removed" and row["person"]:
                count["removed, but photosieve names it"] += 1
            count[reason] += 1
            values = struct.unpack("<512f", base64.b64decode(row["vector"]))
            vector = json.dumps([round(value, 6) for value in values])
            cells = [row["id"], *(row[key] for key in BOX), group]
            cells += [before["id"] if before else "", reason, sure, vector]
            out.write("\t".join(map(str, cells)) + "\n")
    lost = [row for at, row in enumerate(old) if at not in kept and row["cluster_id"]]
    lost = [row for row in lost if int(row["cluster_id"]) > 0]
    count["lost with a name"] = sum(
        titles.get(row["cluster_id"], "") != "" for row in lost
    )
    count["lost without a name"] = len(lost) - count["lost with a name"]
    total = sum(titles.get(row["cluster_id"], "") != "" for row in old)
    print(f"old faces: {len(old)}, with a name: {total}")
    for reason, number in count.most_common():
        print(f"{reason}: {number}")


if __name__ == "__main__":
    main(*sys.argv[1:])
