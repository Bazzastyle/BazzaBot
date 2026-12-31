#!/usr/bin/env python3
"""Converts the site markdown (site/content/<lang>/) into the repository's own docs/ files (docs/ and docs/en/).

usage: python3 site/to-docs.py          # run it after editing the site texts; CI fails if docs/ is out of sync
"""
import json, os, re, sys

ROOT = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.dirname(ROOT)
GH = {'bazzabot': 'https://github.com/Bazzastyle/BazzaBot', 'bazzauserbot': 'https://github.com/Bazzastyle/BazzaUserBot'}

CFG = {
    'bazzabot': {
        # site slug -> doc file (None = composed from sections of another page)
        'pages': {'installation': 'installation', 'configuration': 'configuration', 'routing': 'routing', 'webhook': 'webhook',
                  'api-types': 'api-and-types', 'reliability': 'reliability', 'database': 'database', 'testing': 'testing',
                  'reference': 'reference'},
        'compose': {'design-notes': dict(
            titles={'it': 'Note di design', 'en': 'Design notes'},
            sections=[('it', '## Scelte di design', None), ('en', '## Design notes', None)],
            check={'it': '### Checklist di sicurezza per i tuoi bot', 'en': '### Security checklist for your bots'},
            body={'it': '## Scelte di design', 'en': '## Design notes'},
            checktitle={'it': 'Checklist di sicurezza per i tuoi bot', 'en': 'Security checklist for your bots'})},
        'project': {'it': '../VERSIONING.md', 'en': '../../VERSIONING.en.md'},
        'other': ('BazzaUserBot', GH['bazzauserbot']),
    },
    'bazzauserbot': {
        'pages': {'installation': 'installation', 'configuration': 'configuration', 'routing': 'routing', 'tl': 'tl',
                  'deploy': 'deploy', 'reference': 'reference'},
        'compose': {'testing': dict(
            titles={'it': 'Test, qualità e sicurezza', 'en': 'Tests, quality and security'},
            body={'it': '## Test e qualità', 'en': '## Tests and quality'},
            check={'it': '### Checklist di sicurezza', 'en': '### Security checklist'},
            checktitle={'it': 'Checklist di sicurezza', 'en': 'Security checklist'})},
        'project': {'it': '../VERSIONING.md', 'en': '../../VERSIONING.en.md'},
        'other': ('BazzaBot', GH['bazzabot']),
    },
}
SITE_FILES = {}  # filled per project: lang -> slug -> text


def repo_slug(title):
    return re.sub(r' ', '-', re.sub(r'[^\w\s\-]', '', title.strip().lower(), flags=re.U))


def site_slug(t):
    t = re.sub(r'`', '', t).lower()
    t = re.sub(r'[^\w\s-]', '', t, flags=re.U)
    return re.sub(r'[\s_]+', '-', t.strip()) or 'sezione'


def headings(text):
    out, fence = [], False
    for line in text.split('\n'):
        if line.startswith('```'):
            fence = not fence
        elif not fence:
            m = re.match(r'(#{1,6}) (.+)$', line)
            if m:
                out.append(m.group(2).strip())
    return out


def section(text, heading):
    """Body of the section that starts with `heading` (until next heading of same or higher level)."""
    lines = text.split('\n')
    level = len(heading.split(' ')[0])
    start = next(i for i, l in enumerate(lines) if l.strip() == heading)
    end = len(lines)
    fence = False
    for i in range(start + 1, len(lines)):
        if lines[i].startswith('```'):
            fence = not fence
        m = re.match(r'(#{1,6}) ', lines[i])
        if not fence and m and len(m.group(1)) <= level:
            end = i
            break
    return '\n'.join(lines[start + 1:end]).strip('\n')


def main(proj):
    cfg = CFG[proj]
    texts = {}
    for lang in ('it', 'en'):
        d = os.path.join(ROOT, 'content', lang)
        texts[lang] = {re.sub(r'^\d+-|\.md$', '', f): open(os.path.join(d, f), encoding='utf-8').read() for f in os.listdir(d) if f.endswith('.md')}

    # build composed pages first
    pages = {lang: {} for lang in texts}   # lang -> docname -> markdown
    srcmap = {}                            # site slug -> docname
    for slug, doc in cfg['pages'].items():
        srcmap[slug] = doc
        for lang in texts:
            pages[lang][doc] = texts[lang][slug]
    proj_slug = 'project'
    for doc, c in cfg['compose'].items():
        for lang in texts:
            src = texts[lang][proj_slug]
            body = section(src, c['body'][lang])
            check = section(src, c['check'][lang])
            if proj == 'bazzabot':
                md = '# %s\n\n%s\n\n## %s\n\n%s\n' % (c['titles'][lang], body, c['checktitle'][lang], check)
            else:
                md = '# %s\n\n## %s\n\n%s\n\n## %s\n\n%s\n' % (c['titles'][lang], c['body'][lang][3:], body, c['checktitle'][lang], check)
            pages[lang][doc] = md
        srcmap[doc] = doc

    # anchors: site slug -> repo slug, per doc/lang
    anchors = {}
    for lang in pages:
        for doc, text in pages[lang].items():
            m = {}
            for h in headings(text):
                m[site_slug(h)] = repo_slug(h)
            anchors[(lang, doc)] = m

    def rewrite(lang, doc, text):
        def fix(t):
            if t.startswith(('http', 'mailto', '#')):
                return t
            if t.startswith('../../Bazza'):
                return cfg['other'][1]
            path, _, frag = t.partition('#')
            if not path.endswith('.html'):
                return t
            slug = path[:-5]
            if slug == 'project':
                return cfg['project'][lang]
            if slug == 'index':
                return '../README.md' if lang == 'it' else '../../README.en.md'
            target = srcmap[slug]
            fr = ''
            if frag:
                known = anchors[(lang, target)]
                if frag not in known:
                    print('WARN anchor not found', lang, doc, t)
                fr = '#' + known.get(frag, frag)
            return '%s.md%s' % (target, fr)
        text = re.sub(r'<div class="cards">.*?</div>\n?', '', text, flags=re.S)
        return re.sub(r'\]\(([^)\s]+)\)', lambda m: '](%s)' % fix(m.group(1)), text)

    out_root = os.path.join(REPO, 'docs')
    os.makedirs(os.path.join(out_root, 'en'), exist_ok=True)
    for lang in pages:
        for doc, text in pages[lang].items():
            body = rewrite(lang, doc, text)
            if lang == 'it':
                header = '[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/%s.md)' % doc
                path = os.path.join(out_root, doc + '.md')
            else:
                header = '[← README](../../README.en.md) · [🇮🇹 Italiano](../%s.md) · 🇬🇧 English' % doc
                path = os.path.join(out_root, 'en', doc + '.md')
            open(path, 'w', encoding='utf-8').write(header + '\n\n' + body.rstrip('\n') + '\n')


if __name__ == '__main__':
    main(json.load(open(os.path.join(ROOT, 'config.json'), encoding='utf-8'))['name'].lower())
