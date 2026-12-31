(function(){
var D=document,B=D.body,root=D.documentElement;
if(B.dataset.accent)root.style.setProperty('--accent',B.dataset.accent);
try{localStorage.setItem('bz-lang',B.dataset.lang)}catch(e){}
// theme
var tb=D.getElementById('theme');
if(tb)tb.onclick=function(){var cur=root.dataset.theme;var dark=cur==='dark'||(cur==='auto'&&matchMedia('(prefers-color-scheme:dark)').matches);var n=dark?'light':'dark';root.dataset.theme=n;try{localStorage.setItem('bz-theme',n)}catch(e){}};
// burger
var bg=D.getElementById('burger'),sd=D.getElementById('side');
if(bg)bg.onclick=function(){sd.classList.toggle('open')};
// light syntax highlight
var KW='abstract|and|array|as|break|case|catch|class|clone|const|continue|declare|default|do|echo|else|elseif|enum|extends|final|finally|fn|for|foreach|function|if|implements|instanceof|interface|match|namespace|new|null|private|protected|public|readonly|require|require_once|return|static|switch|throw|trait|true|false|try|use|while|yield|self|void|int|string|bool|float|mixed|never';
function esc(s){return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')}
function hlPhp(src){
  var re=new RegExp('(\\/\\/[^\\n]*|#[^\\n]*|\\/\\*[\\s\\S]*?\\*\\/)|(\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*")|(\\$\\w+)|\\b('+KW+')\\b|\\b(\\d+(?:\\.\\d+)?)\\b|(\\w+)(?=\\()|(->|::)(\\w+)','g');
  return src.replace(re,function(m,c,s,v,k,n,f,op,mem){
    if(c)return '<span class="c">'+esc(c)+'</span>';if(s)return '<span class="s">'+esc(s)+'</span>';
    if(v)return '<span class="v">'+v+'</span>';if(k)return '<span class="k">'+k+'</span>';
    if(n)return '<span class="n">'+n+'</span>';if(f)return '<span class="f">'+f+'</span>';
    if(op)return esc(op)+'<span class="f">'+mem+'</span>';return esc(m)});
}
function hlSimple(src,lang){
  return src.split('\n').map(function(l){
    if(/^\s*#/.test(l))return '<span class="c">'+esc(l)+'</span>';
    if(lang==='dotenv'||lang==='env'||lang==='ini'){var m=l.match(/^(\s*[A-Z0-9_]+)(=)(.*)$/);if(m){var val=m[3],cm='';var ci=val.search(/\s#/);if(ci>=0){cm=val.slice(ci);val=val.slice(0,ci)}return '<span class="k">'+esc(m[1])+'</span>=<span class="s">'+esc(val)+'</span>'+(cm?'<span class="c">'+esc(cm)+'</span>':'')}}
    if(lang==='bash'||lang==='sh'){return esc(l).replace(/^(\s*\$?\s*)(composer|php|git|cp|cd|mkdir|systemctl|journalctl|vendor\/bin\/phpunit|XDEBUG_MODE=\w+|TELEGRAM_\w+=\S+|infection|curl)\b/,'$1<span class="f">$2</span>').replace(/(\s)(--?[\w-]+)/g,'$1<span class="n">$2</span>')}
    return esc(l)}).join('\n');
}
D.querySelectorAll('pre > code').forEach(function(c){
  var lang=(c.className.match(/language-(\w+)/)||[])[1]||'text',src=c.textContent;
  if(lang==='php')c.innerHTML=hlPhp(src);else if(lang!=='text'&&lang!=='json')c.innerHTML=hlSimple(src,lang);
  var b=D.createElement('button');b.className='copy';b.textContent=B.dataset.copy;
  b.onclick=function(){(navigator.clipboard?navigator.clipboard.writeText(src):Promise.reject()).then(function(){b.textContent=B.dataset.copied;setTimeout(function(){b.textContent=B.dataset.copy},1400)},function(){})};
  c.parentNode.appendChild(b);
});
// toc scrollspy
var links=[].slice.call(D.querySelectorAll('.toc a'));
if(links.length&&'IntersectionObserver' in window){
  var map={};links.forEach(function(a){map[a.getAttribute('href').slice(1)]=a});
  var io=new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting){links.forEach(function(a){a.classList.remove('on')});var a=map[e.target.id];if(a)a.classList.add('on')}})},{rootMargin:'-70px 0px -75% 0px'});
  D.querySelectorAll('article h2,article h3').forEach(function(h){io.observe(h)});
}
// search
var q=D.getElementById('q'),res=D.getElementById('results');
if(q&&window.BZ_INDEX){
  var idx=window.BZ_INDEX;
  function norm(s){return s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g,'')}
  idx.forEach(function(r){r._t=norm(r.t);r._x=norm(r.x)});
  q.oninput=function(){
    var v=norm(q.value.trim());if(v.length<2){res.style.display='none';return}
    var terms=v.split(/\s+/),out=[];
    idx.forEach(function(r){var sc=0;for(var i=0;i<terms.length;i++){var t=terms[i];var a=r._t.indexOf(t)>=0,b=r._x.indexOf(t)>=0;if(!a&&!b){sc=-1;break}sc+=(a?10:0)+(b?1:0)}if(sc>0)out.push([sc,r])});
    out.sort(function(a,b){return b[0]-a[0]});out=out.slice(0,12);
    if(!out.length){res.innerHTML='<a><small>'+B.dataset.noresult+'</small></a>'}
    else res.innerHTML=out.map(function(o){var r=o[1];var i=r._x.indexOf(terms[0]);var sn=i>=0?esc(r.x.slice(Math.max(0,i-40),i+90)):esc(r.x.slice(0,110));return '<a href="'+r.u+'"><b>'+esc(r.t)+'</b><small>'+esc(r.p)+' — …'+sn+'…</small></a>'}).join('');
    res.style.display='block';
  };
  D.addEventListener('click',function(e){if(!res.contains(e.target)&&e.target!==q)res.style.display='none'});
  D.addEventListener('keydown',function(e){if(e.key==='/'&&D.activeElement!==q&&!/INPUT|TEXTAREA/.test(D.activeElement.tagName)){e.preventDefault();q.focus()}if(e.key==='Escape'){res.style.display='none';q.blur()}});
}
})();
