#!/usr/bin/env python3
"""Static documentation builder (no dependencies).

usage: python3 site/build.py [OUT_DIR]      # default: site/_build

site/content/<lang>/NN-slug.md + site/config.json -> OUT_DIR/{index.html,it/,en/,assets/,.nojekyll}
"""
import html, os, re, shutil, sys, json

ROOT = os.path.dirname(os.path.abspath(__file__))

# ---------------------------------------------------------------- markdown
def inline(s):
    codes = []
    def keep(m):
        codes.append('<code>' + html.escape(m.group(1)) + '</code>')
        return '\x00%d\x00' % (len(codes) - 1)
    s = re.sub(r'`([^`]+)`', keep, s)
    s = html.escape(s, quote=False)
    s = re.sub(r'\*\*(.+?)\*\*', r'<strong>\1</strong>', s)
    s = re.sub(r'(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])', r'<em>\1</em>', s)
    def link(m):
        url = m.group(2).replace('&amp;', '&')
        ext = ' target="_blank" rel="noopener"' if url.startswith('http') else ''
        return '<a href="%s"%s>%s</a>' % (html.escape(url), ext, m.group(1))
    s = re.sub(r'\[([^\]]+)\]\(([^)\s]+)\)', link, s)
    return re.sub(r'\x00(\d+)\x00', lambda m: codes[int(m.group(1))], s)

def slugify(t):
    t = re.sub(r'`', '', t).lower()
    t = re.sub(r'[^\w\s-]', '', t, flags=re.U)
    return re.sub(r'[\s_]+', '-', t.strip()) or 'sezione'

def md(text):
    lines = text.split('\n')
    out, toc, i = [], [], 0
    seen = {}
    def para_end(l):
        return (not l.strip() or re.match(r'(#{1,4} |```|> |\s*[-*] |\s*\d+\. |\|)', l))
    while i < len(lines):
        l = lines[i]
        if not l.strip():
            i += 1; continue
        if l.startswith('<div'):
            buf = []
            while i < len(lines):
                buf.append(lines[i]); i += 1
                if buf[-1].strip() == '</div>': break
            out.append('\n'.join(buf)); continue
        m = re.match(r'```(\w*)\s*$', l)
        if m:
            lang = m.group(1) or 'text'
            buf = []; i += 1
            while i < len(lines) and not lines[i].startswith('```'):
                buf.append(lines[i]); i += 1
            i += 1
            out.append('<pre data-lang="%s"><code class="language-%s">%s</code></pre>' % (lang, lang, html.escape('\n'.join(buf))))
            continue
        m = re.match(r'(#{1,4}) (.+)$', l)
        if m:
            lvl, title = len(m.group(1)), m.group(2).strip()
            sid = slugify(title); n = seen.get(sid, 0); seen[sid] = n + 1
            if n: sid += '-%d' % n
            if lvl in (2, 3): toc.append((lvl, sid, re.sub(r'`', '', title)))
            out.append('<h%d id="%s">%s<a class="anchor" href="#%s" aria-label="link">#</a></h%d>' % (lvl, sid, inline(title), sid, lvl))
            i += 1; continue
        if l.startswith('> '):
            buf = []
            while i < len(lines) and lines[i].startswith('>'):
                buf.append(lines[i][1:].lstrip()); i += 1
            body = '\n'.join(buf)
            kind = ''
            mm = re.match(r'\*\*(Nota|Note|Attenzione|Warning|Sicurezza|Security|Importante|Important|Tip|Suggerimento)[:.]?\*\*:?\s*', body)
            if mm:
                kind = {'nota':'note','note':'note','attenzione':'warn','warning':'warn','sicurezza':'sec','security':'sec','importante':'warn','important':'warn','tip':'tip','suggerimento':'tip'}[mm.group(1).lower()]
            out.append('<blockquote class="callout %s">%s</blockquote>' % (kind, md(body)[0]))
            continue
        if l.startswith('|') and i + 1 < len(lines) and re.match(r'\|[\s:|-]+\|?\s*$', lines[i + 1]):
            def cells(r):
                r = r.strip()
                if r.startswith('|'): r = r[1:]
                if r.endswith('|') and not r.endswith('\\|'): r = r[:-1]
                return [c.strip().replace('\\|', '|') for c in re.split(r'(?<!\\)\|', r)]
            head = cells(l); i += 2; rows = []
            while i < len(lines) and lines[i].startswith('|'):
                rows.append(cells(lines[i])); i += 1
            hd = '' if not any(c.strip() for c in head) else '<thead><tr>' + ''.join('<th>%s</th>' % inline(c) for c in head) + '</tr></thead>'
            t = '<div class="tablewrap"><table>' + hd + '<tbody>'
            for r in rows:
                t += '<tr>' + ''.join('<td>%s</td>' % inline(c) for c in r) + '</tr>'
            out.append(t + '</tbody></table></div>')
            continue
        m = re.match(r'(\s*)([-*]|\d+\.) (.*)$', l)
        if m:
            ordered = m.group(2)[0].isdigit()
            base = len(m.group(1))
            items = []
            while i < len(lines):
                mm = re.match(r'(\s*)([-*]|\d+\.) (.*)$', lines[i])
                if mm and len(mm.group(1)) == base:
                    items.append([mm.group(3)]); i += 1
                elif lines[i].strip() and re.match(r'\s{%d,}\S' % (base + 2), lines[i]) and items:
                    items[-1].append(lines[i].strip()); i += 1
                elif not lines[i].strip() and i + 1 < len(lines) and re.match(r'\s{%d,}(\S)' % (base + 2), lines[i + 1] or '') and items:
                    i += 1
                else:
                    break
            tag = 'ol' if ordered else 'ul'
            lis = []
            for it in items:
                # nested lists / code inside an item
                body = '\n'.join(it)
                lis.append('<li>%s</li>' % inline_block(body))
            out.append('<%s>%s</%s>' % (tag, ''.join(lis), tag))
            continue
        buf = [l]; i += 1
        while i < len(lines) and not para_end(lines[i]):
            buf.append(lines[i]); i += 1
        out.append('<p>%s</p>' % inline(' '.join(x.strip() for x in buf)))
    return '\n'.join(out), toc

def inline_block(body):
    # list item body: first lines inline, nested list lines rendered recursively
    parts = body.split('\n')
    head, rest = [], []
    for k, p in enumerate(parts):
        if re.match(r'\s*([-*]|\d+\.) ', p) and k > 0:
            rest = parts[k:]; break
        head.append(p)
    s = inline(' '.join(h.strip() for h in head))
    if rest:
        s += md('\n'.join(r[2:] if r.startswith('  ') else r for r in rest))[0]
    return s

# ---------------------------------------------------------------- layout
UI = {
    'it': dict(menu='Menu', onpage='In questa pagina', search='Cerca nella documentazione…', prev='Precedente', next='Successiva',
               home='Home', lang='Lingua', theme='Tema', copy='Copia', copied='Copiato', noresult='Nessun risultato',
               foot='Documentazione generata dal codice sorgente e dalle note di rilascio del framework.', version='Versione', github='Repository GitHub', packagist='Pacchetto Packagist'),
    'en': dict(menu='Menu', onpage='On this page', search='Search the documentation…', prev='Previous', next='Next',
               home='Home', lang='Language', theme='Theme', copy='Copy', copied='Copied', noresult='No results',
               foot='Documentation written from the framework source code and release notes.', version='Version', github='GitHub repository', packagist='Packagist package'),
}

def page_html(cfg, lang, pages, idx, toc, body):
    ui = UI[lang]
    other = 'en' if lang == 'it' else 'it'
    slug = pages[idx]['slug']
    nav = ''
    for g in cfg['groups'][lang]:
        nav += '<div class="navgroup"><div class="navtitle">%s</div>' % html.escape(g['title'])
        for s in g['pages']:
            p = next(x for x in pages if x['slug'] == s)
            cls = ' class="active"' if s == slug else ''
            nav += '<a%s href="%s.html">%s</a>' % (cls, s, html.escape(p['title']))
        nav += '</div>'
    tochtml = ''.join('<a class="l%d" href="#%s">%s</a>' % (lv, sid, html.escape(t)) for lv, sid, t in toc)
    prev = pages[idx - 1] if idx > 0 else None
    nxt = pages[idx + 1] if idx + 1 < len(pages) else None
    pn = '<nav class="pn">'
    pn += ('<a class="prev" href="%s.html"><small>← %s</small><span>%s</span></a>' % (prev['slug'], ui['prev'], html.escape(prev['title']))) if prev else '<span></span>'
    pn += ('<a class="next" href="%s.html"><small>%s →</small><span>%s</span></a>' % (nxt['slug'], ui['next'], html.escape(nxt['title']))) if nxt else '<span></span>'
    pn += '</nav>'
    title = '%s — %s' % (pages[idx]['title'], cfg['name'])
    return f'''<!DOCTYPE html>
<html lang="{lang}" data-theme="auto">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{html.escape(title)}</title>
<meta name="description" content="{html.escape(cfg['desc'][lang])}">
<link rel="alternate" hreflang="{other}" href="../{other}/{slug}.html">
<link rel="icon" href="../assets/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="../assets/docs.css">
<script>try{{var t=localStorage.getItem('bz-theme');if(t)document.documentElement.dataset.theme=t;}}catch(e){{}}</script>
</head>
<body data-lang="{lang}" data-copy="{ui['copy']}" data-copied="{ui['copied']}" data-noresult="{ui['noresult']}" data-accent="{cfg['accent']}">
<header class="top">
  <button class="burger" aria-label="{ui['menu']}" id="burger">☰</button>
  <a class="brand" href="index.html"><span class="logo">{cfg['logo']}</span><span>{cfg['name']}</span><span class="ver">v{cfg['version']}</span></a>
  <div class="search"><input id="q" type="search" placeholder="{ui['search']}" autocomplete="off"><div id="results"></div></div>
  <div class="tools">
    <a class="pill" href="../{other}/{slug}.html" title="{ui['lang']}">{'🇬🇧 EN' if lang=='it' else '🇮🇹 IT'}</a>
    <button class="pill" id="theme" title="{ui['theme']}">◐</button>
  </div>
</header>
<div class="layout">
  <aside class="side" id="side">{nav}
    <div class="navgroup"><div class="navtitle">Links</div>
      <a href="{cfg['github']}" target="_blank" rel="noopener">{ui['github']} ↗</a>
      <a href="{cfg['packagist']}" target="_blank" rel="noopener">{ui['packagist']} ↗</a>
      <a href="{cfg['other_url']}">{cfg['other_name']} →</a>
    </div>
  </aside>
  <main class="content" id="main">
    <article>
{body}
    </article>
    {pn}
    <footer class="foot">{ui['foot']} · {cfg['name']} {ui['version']} {cfg['version']} · MIT</footer>
  </main>
  <aside class="toc"><div class="toctitle">{ui['onpage']}</div>{tochtml}</aside>
</div>
<script src="../assets/search-{lang}.js"></script>
<script src="../assets/docs.js"></script>
</body>
</html>
'''

def build(out):
    cfg = json.load(open(os.path.join(ROOT, 'config.json'), encoding='utf-8'))
    proj = cfg['name']
    os.makedirs(out, exist_ok=True)
    os.makedirs(os.path.join(out, 'assets'), exist_ok=True)
    for f in ('docs.css', 'docs.js'):
        shutil.copy(os.path.join(ROOT, 'assets', f), os.path.join(out, 'assets', f))
    open(os.path.join(out, 'assets', 'favicon.svg'), 'w').write(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" rx="14" fill="%s"/><text x="32" y="44" font-size="34" text-anchor="middle" font-family="sans-serif" font-weight="700" fill="#fff">%s</text></svg>' % (cfg['accent'], cfg['mono']))
    for lang in ('it', 'en'):
        d = os.path.join(ROOT, 'content', lang)
        files = sorted(f for f in os.listdir(d) if f.endswith('.md'))
        pages = []
        for f in files:
            raw = open(os.path.join(d, f), encoding='utf-8').read()
            m = re.match(r'#\s+(.+)\n', raw)
            title = m.group(1).strip()
            pages.append(dict(slug=re.sub(r'^\d+-|\.md$', '', f), title=title, raw=raw))
        os.makedirs(os.path.join(out, lang), exist_ok=True)
        index = []
        for idx, p in enumerate(pages):
            body, toc = md(p['raw'])
            open(os.path.join(out, lang, p['slug'] + '.html'), 'w', encoding='utf-8').write(page_html(cfg, lang, pages, idx, toc, body))
            # search index: sections
            secs = re.split(r'\n(?=#{2,3} )', p['raw'])
            for s in secs:
                mh = re.match(r'(#{1,3}) (.+)\n', s)
                if not mh: continue
                text = re.sub(r'```.*?```', lambda m: m.group(0).replace('```', ' '), s, flags=re.S)
                text = re.sub(r'[`*#|>\[\]()]', ' ', text)
                text = re.sub(r'\s+', ' ', text)[:1200]
                anchor = '' if mh.group(1) == '#' else '#' + slugify(mh.group(2))
                index.append(dict(t=re.sub('`', '', mh.group(2)), p=p['title'], u=p['slug'] + '.html' + anchor, x=text))
        open(os.path.join(out, 'assets', 'search-%s.js' % lang), 'w', encoding='utf-8').write('window.BZ_INDEX=' + json.dumps(index, ensure_ascii=False) + ';')
        print(proj, lang, len(pages), 'pages')
    open(os.path.join(out, '.nojekyll'), 'w').close()
    # root: language chooser / redirect
    ph = cfg
    open(os.path.join(out, 'index.html'), 'w', encoding='utf-8').write(f'''<!DOCTYPE html>
<html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{ph['name']} — Documentation / Documentazione</title>
<link rel="icon" href="assets/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="assets/docs.css">
<script>try{{var t=localStorage.getItem('bz-theme');if(t)document.documentElement.dataset.theme=t;}}catch(e){{}}
(function(){{var l=(localStorage.getItem('bz-lang')||navigator.language||'it').slice(0,2)==='it'?'it':'en';if(!location.hash&&!/choose/.test(location.search))location.replace(l+'/index.html');}})();</script>
</head><body class="chooser" style="--accent:{ph['accent']}"><main class="choose"><div class="logo big">{ph['logo']}</div><h1>{ph['name']}</h1>
<p>{html.escape(ph['desc']['it'])}</p><p class="muted">{html.escape(ph['desc']['en'])}</p>
<div class="btns"><a class="btn" href="it/index.html" onclick="localStorage.setItem('bz-lang','it')">🇮🇹 Italiano</a><a class="btn" href="en/index.html" onclick="localStorage.setItem('bz-lang','en')">🇬🇧 English</a></div></main></body></html>
''')

if __name__ == '__main__':
    build(os.path.abspath(sys.argv[1]) if len(sys.argv) > 1 else os.path.join(ROOT, '_build'))
