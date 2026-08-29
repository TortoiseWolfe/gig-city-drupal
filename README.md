# Gig City Drupal — a teaching build

A Drupal 11 site built with recipes, single-directory components and Docker. This is the
companion repository for the **How We Built It** series: fourteen posts covering how to
install it, theme it, model the content, wire up a calendar and forms, and deploy it.

Read the series: https://www.example.org/blog

## What this is

A sanitised extract of a working co-op website, published so you can follow the tutorial
against real code instead of snippets. The machinery is all here: the recipe, the theme,
the custom modules, the Docker setup and the install scripts.

## What this is not

The site itself. The published articles, the brand marks, the contact details and the
production configuration aren't in this repository, and neither is anything that would
identify a member. Where a value would have been private it's a placeholder. Where a mark
would have been the co-op's, it's gone.

So the site you build from this looks plain. That's deliberate. The structure is the point.

## Run it

```bash
git clone https://github.com/TortoiseWolfe/gig-city-drupal.git
cd gig-city-drupal
cp .env.example .env
make up
```

The defaults work for local development. Every password in `.env.example` is a placeholder
starting `changeme_`, so change them before this goes anywhere but your own machine.

Then open http://localhost:8081.

## Layout

| Path | What lives there |
|---|---|
| `recipes/gig_city_demo/` | The recipe: config, config actions, post-install |
| `themes/byte_theme/` | The theme and its single-directory components |
| `modules/` | Custom modules for calendar import, ICS export and menus |
| `docs/RECIPE-01..12` | The written build, one document per step |
| `scripts/` | Install and drush helpers the Makefile calls |
| `compose.yaml`, `Makefile` | The Docker stack |

## Found something wrong?

The series asks readers to check the posts against this code and open an issue where they
disagree. That's why it's published, so please do. One problem per issue, and say which
post section and which file you were looking at.

## Licence

GPL-2.0-or-later, the same licence as Drupal, which this derives from. See `LICENSE`.
Upstream package authors keep their own credit in `composer.lock`.
