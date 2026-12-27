"""Take back the new names that also fit another person.

usage: names.py < faces.tsv > clear.tsv

It reads and writes the ``faces.tsv`` of photosieve and needs numpy and pandas,
so it runs in the image of the engine. A new name stays only when the face is
closer to its person than to each other person by ``LEAD``. The likeness to a
person is the mean of the ``BEST`` most similar named faces. The named faces of
the same track count as -1. So a person with fewer than ``BEST`` named faces
outside the track gets no new name, also when the name is right. A person with
fewer than ``BEST`` named faces is no rival. The command prints only counts.
"""

import base64
import sys

import numpy as np
import pandas as pd

LEAD = 0.1
BEST = 3
SIZE = 512


def vectors(rows):
    """Return one vector per face, zeros for a face without one."""
    raw = [base64.b64decode(text) or bytes(4 * SIZE) for text in rows["vector"]]
    return np.frombuffer(b"".join(raw), "<f4").reshape(-1, SIZE)


def leads(new, known):
    """Return how much closer each new face is to its person than to the next one."""
    person, track = known["person"].to_numpy(), known["track"].to_numpy()
    of = {name: np.flatnonzero(person == name) for name in np.unique(person)}
    named, found = vectors(known), []
    for vector, own, scene in zip(
        vectors(new), new["person"], new["track"], strict=True
    ):
        likeness = np.where(track == scene, -1, named @ vector)
        near = {
            name: np.sort(likeness[rows])[-BEST:].mean()
            for name, rows in of.items()
            if name == own or len(rows) >= BEST
        }
        mine = near.pop(own)
        found.append(mine - max(near.values(), default=-1))
    return np.array(found)


def main():
    """Copy the table without the unclear names."""
    faces = pd.read_csv(
        sys.stdin, sep="\t", dtype=str, quoting=3, keep_default_na=False
    )
    named = faces["person"] != ""
    known = faces[named & (faces["source"] == "known")]
    new = faces[named & (faces["source"] != "known")]
    unclear = new.index[leads(new, known) < LEAD]
    faces.loc[unclear, ["person", "source"]] = ""
    faces.to_csv(sys.stdout, sep="\t", index=False, quoting=3)
    print(f"new names: {len(new)}, taken back: {len(unclear)}", file=sys.stderr)


if __name__ == "__main__":
    main()
