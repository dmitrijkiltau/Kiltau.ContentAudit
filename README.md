# Kiltau.ContentAudit

A backend module for Neos CMS, *Management → Content audit*, that lists pages due for a review and content without meta descriptions or alternative texts, and links into the editor. It never changes content.

![The page tree with the finding filter on the left and one page opened, showing a due review, a missing meta description and a missing alternative text](Documentation/content-audit.png)

## Requirements

- Neos 9.2 or later (9.x), MySQL or MariaDB

## Installation

Run these in the root of your Neos installation:

```bash
composer require kiltau/content-audit
./flow flow:cache:flush
./flow doctrine:migrate
./flow resource:publish
```

## Findings

Each check runs per page and language, on the online sites. Hidden and deleted content, and whatever the user may not read, is left out.

| Finding | Rule | Action |
|---|---|---|
| Review due | The last change and the last review are both older than the interval of the page | *Mark as reviewed* |
| Missing meta description | The page has a `metaDescription`, it is empty, and the page is not `noindex` | *Ignore* |
| Missing alternative text | An image has no alternative text | *Ignore* |

- The last change is the newest edit of the page or its content, at the time of the edit rather than of the publish. Pages below don't count.
- A new language variant counts from the day it was created, imported content from the day of the import.
- An ignored alternative text is reported again once the image is replaced, not after cropping it. Ignoring also covers decorative images.
- A language without its own variant of a page does not list it, even if a fallback shows it there.

## Owner and review interval

Both are set per page in the module and apply to all languages. An empty field takes the value of the nearest page above.

## Configuration

```yaml
Kiltau:
  ContentAudit:
    # months, 0 for never
    defaultReviewIntervalMonths: 12
    # image property: property with its alternative text
    alternativeTexts:
      image: alternativeText
```

A node type can leave the audit. An excluded page is not listed, the pages below it are. Excluded content is skipped with everything inside it. Shortcuts are excluded by default.

```yaml
'Vendor.Site:Document.NotFoundPage':
  options:
    contentAudit:
      enabled: false
```

## Access

All editors (`Neos.Neos:AbstractEditor`) can open the module. To limit it, change the permission for the privilege target `Kiltau.ContentAudit:Backend.Module.Management.ContentAudit`. Every writing action needs the permission to edit that content.

## Limits

- Moving, reordering, hiding and deleting content don't count as a change. *Mark as reviewed* covers this.
- A node migration counts as a change and postpones reviews.
- A review covers one language at a time.
- Ignoring cannot be undone in the module.
- There are no notifications: owners see due pages only in the module.
- A large site is scanned in full on every request.

## Development

The module is built on `kiltau/module-ui`. The built files in `Resources/Public/` are committed: after changing a source, run `npm install && npm run build` in the package directory.

## License

[MIT](LICENSE)
