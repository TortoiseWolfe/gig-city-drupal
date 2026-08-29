# Bundled NAICS reference data

`naics-2017.json` is the 2017 North American Industry Classification System
(NAICS) code list — ~2,196 entries, shape `{code, title, description}`. Source:
U.S. Census Bureau *2017 NAICS Descriptions* (public domain). It powers the
`/naics/autocomplete` endpoint wired to the Tech Strategy Tool's sector fields
(#106, item 7).

It is bundled **inside the module** (rather than read from the repo-root
`data/naics/`) because `data/` is not mounted into the runtime container, but
the module directory is (bind mount locally, named volume on Swarm). The
canonical copy + regeneration docs live in `/data/naics/README.md`; keep this
copy in sync when the source is regenerated.
