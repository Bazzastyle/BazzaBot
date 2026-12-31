import os,re,sys,html
bad=0
for root_dir in sys.argv[1:]:
    ids={}
    files=[]
    for d,_,fs in os.walk(root_dir):
        for f in fs:
            if f.endswith('.html'):
                p=os.path.join(d,f); files.append(p)
                t=open(p,encoding='utf-8').read()
                ids[p]=set(re.findall(r'id="([^"]+)"',t))
    for p in files:
        t=open(p,encoding='utf-8').read()
        for m in re.finditer(r'href="([^"]+)"',t):
            h=m.group(1)
            if h.startswith(('http','mailto','javascript')): continue
            path,_,frag=h.partition('#')
            tgt=os.path.normpath(os.path.join(os.path.dirname(p),path)) if path else p
            if not os.path.abspath(tgt).startswith(os.path.abspath(root_dir)): continue  # link to the sibling site: not part of this build
            if path and not os.path.exists(tgt):
                print('MISSING',p,h); bad+=1; continue
            if frag and tgt.endswith('.html') and frag not in ids.get(tgt,ids.get(os.path.abspath(tgt),set())):
                print('BADANCHOR',p,h); bad+=1
print('bad',bad)
