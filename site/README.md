# Documentation website

Source of the website published at <https://bazzastyle.github.io/BazzaBot/> (Italian and English).

```bash
python3 site/build.py site/_build     # build the site (no dependencies; open site/_build/index.html)
python3 site/check.py site/_build     # check internal links and anchors
python3 site/to-docs.py               # regenerate docs/ and docs/en/ from the same texts
```

- `site/content/it/` and `site/content/en/`: the texts, one file per page (the number orders the pages, the first
  `# Title` is the page title). Italian and English must have the same files.
- `site/config.json`: name, version, menu groups and links.
- `docs/` and `docs/en/` are **generated** from `site/content/`: edit the texts here, then run `to-docs.py`.
  The `pages.yml` workflow fails if `docs/` is out of sync, and publishes the site on every push to `master`.
- One-time setup on GitHub: Settings > Pages > Build and deployment > Source: "GitHub Actions".
