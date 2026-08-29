# Bundled UNSPSC reference data

`unspsc-v10.json` is the UNSPSC (United Nations Standard Products and Services
Code) classification — ~23,873 distinct codes across the four levels
(Segment / Family / Class / Commodity), shape `{code, title, description}`
where `description` is the level name. It powers the `/unspsc/autocomplete`
endpoint wired to the Tech Strategy Tool's Key Technologies "Product Type"
field (#106, item 8).

## Source + licence

Derived from the **UNSPSC v10 (2007) codeset** published by Public Works &
Government Services Canada on the Open Government Portal, under the
**Open Government Licence – Canada** (free to redistribute):
- Dataset: https://open.canada.ca/data/en/dataset/92214e02-bb86-433e-81b9-c2a78a518e75
- Source CSV: https://donnees-data.tpsgc-pwgsc.gc.ca/ba2/aev-bas/unspsc-10-0501-2007.csv

### Why v10 (not the current ~v26)

The CURRENT UNSPSC codeset is not cleanly redistributable — the official free
download for non-subscribers is PDF-only; structured (Excel) formats are paid
(store.unspsc.org). The v10 open-government dataset is the cleanly-licensed
structured option. For a strategy-form "Product Type" hint the top-level
Segment/Family/Class codes are the useful granularity and are stable across
versions. If the co-op later needs the current commodity-level codeset, that's
a licensing decision (paid subscription) for the owner — swap the JSON and the
module picks it up.

## Why bundled in the module

Bundled inside the module (not the repo-root `data/`) because `data/` is not
mounted into the runtime container, but the module directory is (bind mount
locally, named volume on Swarm). Same pattern as `cd_naics_autocomplete`.

### Regeneration

```
curl -fsSL 'https://donnees-data.tpsgc-pwgsc.gc.ca/ba2/aev-bas/unspsc-10-0501-2007.csv' -o /tmp/unspsc-v10.csv
# Then dedupe all four levels to {code,title,description=level}, English titles,
# sorted by code — see the converter in the #106-item-8 PR description.
```
