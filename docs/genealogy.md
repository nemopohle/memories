---
description: Import family trees from GEDCOM and connect them to the people in your photos
---

# Family trees

Memories can hold one family tree per archive, imported from a GEDCOM file and
kept up to date from later exports of the same tree. Each person in the tree can
be connected to a person in your photos, which gives them a portrait, a photo
count and a link to their Memories page.

The feature is off by default. Turn it on in **Administration settings →
Memories → Family tree**, or with:

```
occ config:system:set memories.genealogy.enabled --value=true --type=boolean
```

## How trees and permissions fit together

A tree belongs to one **archive folder** — a folder inside one of your timeline
paths, for example `Kernfamilie` or `Familie - mütterlicherseits`. That folder
is the whole permission model:

- Somebody who can open the folder can see the tree.
- Somebody who can write in the folder can import into it and edit assignments.
- Somebody who cannot reach the folder gets nothing, and the API answers the
  same whether the tree does not exist or is simply not theirs.

Because the check asks the file system, team folder and group folder rights
apply as they are. There is no second list of who may see what, and nothing to
keep in sync.

## Importing and updating

Upload a GEDCOM export in **Family tree → Manage**. Nothing is written straight
away: the file is read, compared against what is already there, and you get a
summary before you confirm.

```
New version analysed

+ 4 people added
~ 8 people changed
− 1 person no longer in the file
! 2 assignments to review
```

Updating is the normal case, not the exception. Keep maintaining the tree in
Ancestry (or anywhere else), export again, and upload the new file over the
same tree.

### Why cross references are not enough

A GEDCOM cross reference like `@I123@` identifies a record inside one file. No
exporter promises that it means the same person in the next export, and
Ancestry in particular provides no persistent per-person identifier at all. So
Memories gives every person its own permanent internal id on the import that
first saw them, and treats the cross reference as an ordinary attribute of that
person.

An update matches the new records against the people already stored, in this
order:

1. a stable identifier the file itself provides (`_UID`, `RFN`, `AFN`, `RIN`, …)
2. the cross reference remembered from the previous import
3. identity features: name, birth, death, place, sex
4. the same again, now able to see which parents and partners were already
   matched in the earlier passes

Only clear evidence produces a match. The name on its own never does — two
people who merely share a name are never merged. Anything that stays unclear
becomes a question in the **To review** tab instead of a decision.

`_APID` is deliberately ignored. It identifies an Ancestry *source citation*,
not a person, and two people can cite the same census record.

### What an update does to your assignments

The connection to a person in your photos hangs off the permanent internal id,
never off a cross reference, so it survives any number of updates.

| In the new export | What happens |
| --- | --- |
| Recognised, nothing changed | Assignment untouched |
| Name or date edited slightly | Same person recognised, assignment untouched |
| Not clearly recognisable | Nothing merged, a question is raised, both people stay |
| Missing from the file | Person hidden, **assignment kept** |
| Back in a later export | Same person reused, assignment live again |

A person is never deleted by an import. Deleting a tree is the only thing that
removes people, and it asks first.

### Checking a file before you import it

```
occ memories:genealogy:inspect family.ged
```

This reports what the file contains, which vendor tags it uses, and whether it
carries any stable identifiers.

Give it a second, older export of the same tree and it measures the cross
reference stability directly, and reports what an update would do:

```
occ memories:genealogy:inspect family-2026.ged family-2024.ged
```

### Importing from the command line

Useful for very large files, or to see the effect without touching anything:

```
occ memories:genealogy:import --list-trees
occ memories:genealogy:import family.ged --tree=1 --dry-run
occ memories:genealogy:import family.ged --tree=1
```

## Connecting people to photos

**Family tree → Assignments** lists the people of the tree next to the people
in your photos. Memories proposes matches where it can and marks how far they
can be trusted:

- **certain** — exactly one person of that name in the photos and exactly one
  in the tree
- **likely** / **possible** — a proposal, never applied on its own

An assignment is optional. A person without one is still drawn in the tree,
with a neutral portrait.

Any of the people backends can be the target: people from file metadata
(`memories.xmp_faces.enabled`), from Recognize, or from Face Recognition.

## Supported GEDCOM

GEDCOM 5.5, 5.5.1 and 7.0 are read, in UTF-8, UTF-16, ANSEL or Windows-1252.
`INDI`, `FAM`, `NAME`, `SEX`, `BIRT`, `DEAT`, `CHR`, `BURI`, `MARR`, `DIV`,
`DATE`, `PLAC`, `FAMS`, `FAMC`, `OCCU`, `RESI` and `NOTE` are used; approximate
dates (`ABT 1931`), ranges (`BET 1930 AND 1935`) and partial dates are
understood.

Unknown and vendor specific tags are kept but never stop an import, and a
single damaged line is reported as a warning rather than failing the file.
