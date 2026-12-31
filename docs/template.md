# Template

The template on **Settings → llms.txt** is Markdown. Each `{{token}}` line is
replaced by the links of one post type or taxonomy.

## Tokens

A token is the type's REST base, or its name when it has none:

| Type | Token |
| --- | --- |
| Posts | `{{posts}}` |
| Pages | `{{pages}}` |
| Categories | `{{categories}}` |
| Tags | `{{tags}}` |
| A `recipe` post type with no `rest_base` | `{{recipe}}` |

Two registered types can share a REST base. Their tokens are then the kind and
name, such as `{{post-type-event}}` and `{{taxonomy-events}}`. The same happens
when the REST base and name hold characters a token cannot.

## Headings

The heading directly above a token names its section, so `## Recipes` above
`{{posts}}` renames Posts. A token with no heading above it uses the type's label.

A level 1 heading is the file's title and does not name a section. Section
headings are written at level 2, whatever level the template uses.

An admin's language can differ from the site's. A heading that only repeats a
type's label is then left out of the saved template, so the file shows the label
in the site's language.

## Adding and removing sections

- Ticking a post type adds its heading and token at the bottom of an edited
  template. An unedited template stays the default, which puts post types before
  taxonomies.
- Unticking a post type removes its heading and token.
- A token deleted by hand comes back at the bottom. To remove a section, untick
  the post type or use the `llms_txt_taxonomies` filter.
- Clearing the field restores the default.

## What is removed from the text

The template keeps its Markdown. Tags, control characters and invisible characters
are removed, and a link to anything but a relative, `http`, `https` or `mailto` URL
points to `#`. The text is cut at 5,000 characters, not counting tokens and their
headings.

Titles and descriptions are treated more strictly, because editors write them:

- Tags are removed, including those written as entities such as `&lt;img&gt;`.
- Line breaks become spaces, so a title cannot start a heading or a list item.
- Square brackets become parentheses, so a title cannot add a link.
- Invisible characters are removed. They can reorder text or hide instructions
  from a person reading the file.

Other characters are written as they are, so `*` or `_` in a title can show as
emphasis in a Markdown viewer. Flags built from invisible tag characters, such as
England's, show as a plain black flag.
