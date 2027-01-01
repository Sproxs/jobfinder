# Baut project/Main.dc.html aus vorlage.html, stil.css, daten.js und logik.js.
# Aufruf aus diesem Ordner: python3 bauen.py
import re
from icons import I
def ic(n): return f'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="{I[n]}"></path></svg>'
Z=lambda r:f'<span class="{{{{ {r}.zk }}}}" style="{{{{ {r}.zs }}}}" role="img" aria-label="{{{{ {r}.scoreText }}}}"><i class="{{{{ {r}.jk }}}}"></i><i class="ds"><i class="{{{{ {r}.jk }}}}"></i></i><b>{{{{ {r}.score }}}}</b></span>'
LZ='<span class="zeichen" style="{{ logoZ }}" aria-hidden="true"><i class="js f-Vor"></i><i class="ds"><i class="js f-Vor"></i></i></span>'
M={
'Z':Z,
'ZR':lambda r:f'<sc-if value="{{{{ {r}.zeig }}}}">{Z(r)}</sc-if><sc-if value="{{{{ {r}.waehl }}}}"><span class="ring" aria-hidden="true">[[haken]]</span></sc-if>',
'FAKT':lambda r:f'<p class="fakten"><span><i class="{{{{ {r}.fk }}}}"></i>{{{{ {r}.modell }}}}</span><span>{{{{ {r}.ort }}}}, {{{{ {r}.km }}}} km</span><span>{{{{ {r}.gehaltText }}}}</span></p>',
'MARK':lambda r:f'<sc-for list="{{{{ {r}.marken }}}}" as="m"><p class="merk">{{{{ m }}}}</p></sc-for>',
'TUN':lambda r:f'<div class="tun"><sc-if value="{{{{ {r}.neu }}}}"><button class="kn" onClick="{{{{ {r}.merken }}}}">Merken</button></sc-if><sc-if value="{{{{ {r}.gemerkt }}}}"><button class="kn an" aria-pressed="true" onClick="{{{{ {r}.entmerken }}}}">Gemerkt</button></sc-if><sc-if value="{{{{ {r}.offen }}}}"><button class="kn leise" onClick="{{{{ {r}.verwerfen }}}}">Verwerfen</button></sc-if><sc-if value="{{{{ {r}.raus }}}}"><button class="kn" onClick="{{{{ {r}.zurueckholen }}}}">Doch aufnehmen</button></sc-if></div>',
'TABS':lambda l:f'<div class="gross" role="tablist"><sc-for list="{{{{ {l} }}}}" as="t" hint-placeholder-count="3"><button role="tab" aria-selected="{{{{ t.an }}}}" onClick="{{{{ t.los }}}}">{{{{ t.text }}}}<sc-if value="{{{{ t.zahl }}}}"><small>{{{{ t.zahl }}}}</small></sc-if></button></sc-for></div>',
'BLOCK':lambda l:f'''<sc-for list="{{{{ {l} }}}}" as="k"><section class="block"><sc-if value="{{{{ k.titel }}}}"><h2>{{{{ k.titel }}}}</h2></sc-if><sc-for list="{{{{ k.z }}}}" as="z">
<sc-if value="{{{{ z.txt }}}}"><p class="{{{{ z.kl }}}}">{{{{ z.txt }}}}</p></sc-if>
<sc-if value="{{{{ z.inp }}}}"><label><span class="beschr">{{{{ z.label }}}}</span><input class="feldein" type="{{{{ z.typ }}}}" placeholder="{{{{ z.ph }}}}" value="{{{{ z.wert }}}}" onChange="{{{{ z.set }}}}"></label></sc-if>
<sc-if value="{{{{ z.area }}}}"><label><span class="beschr">{{{{ z.label }}}}</span><textarea class="feldein" rows="{{{{ z.n }}}}" value="{{{{ z.wert }}}}" onChange="{{{{ z.set }}}}"></textarea></label></sc-if>
<sc-if value="{{{{ z.sel }}}}"><label><span class="beschr">{{{{ z.label }}}}</span><select class="feldein" value="{{{{ z.wert }}}}" onChange="{{{{ z.set }}}}"><sc-for list="{{{{ z.l }}}}" as="o"><option value="{{{{ o.t }}}}">{{{{ o.t }}}}</option></sc-for></select></label></sc-if>
<sc-if value="{{{{ z.sw }}}}"><div class="zl"><span><b>{{{{ z.label }}}}</b><br><span class="hilfe">{{{{ z.info }}}}</span></span><button class="schalter" role="switch" aria-checked="{{{{ z.an }}}}" aria-label="{{{{ z.label }}}}" onClick="{{{{ z.um }}}}"><i></i></button></div></sc-if>
<sc-if value="{{{{ z.btn }}}}"><div class="leiste"><sc-for list="{{{{ z.l }}}}" as="b"><button class="{{{{ b.k }}}}" onClick="{{{{ b.los }}}}">{{{{ b.text }}}}</button></sc-for></div></sc-if>
<sc-if value="{{{{ z.det }}}}"><details><summary>{{{{ z.titel }}}}</summary><sc-for list="{{{{ z.l }}}}" as="b"><p>{{{{ b.t }}}}</p></sc-for></details></sc-if>
<sc-if value="{{{{ z.rad }}}}"><div role="radiogroup" aria-label="{{{{ z.label }}}}"><span class="beschr">{{{{ z.label }}}}</span><div class="wege"><sc-for list="{{{{ z.l }}}}" as="b"><button role="radio" aria-checked="{{{{ b.an }}}}" onClick="{{{{ b.los }}}}"><i></i><span><b>{{{{ b.t }}}}</b><br><span class="hilfe">{{{{ b.i }}}}</span></span></button></sc-for></div></div></sc-if>
<sc-if value="{{{{ z.chk }}}}"><div><span class="beschr">{{{{ z.label }}}}</span><div class="leiste eng"><sc-for list="{{{{ z.l }}}}" as="b"><button class="chip" aria-pressed="{{{{ b.an }}}}" onClick="{{{{ b.los }}}}">{{{{ b.t }}}}</button></sc-for></div></div></sc-if>
<sc-if value="{{{{ z.ls }}}}"><div><sc-for list="{{{{ z.l }}}}" as="b"><div class="zw"><div><h3>{{{{ b.a }}}}</h3><p class="bruch">{{{{ b.b }}}}</p></div><sc-if value="{{{{ b.hat }}}}"><div class="leiste eng"><sc-for list="{{{{ b.l }}}}" as="x"><button class="{{{{ x.k }}}}" onClick="{{{{ x.los }}}}">{{{{ x.text }}}}</button></sc-for></div></sc-if></div></sc-for></div></sc-if>
<sc-if value="{{{{ z.tab }}}}"><div class="scroll"><table class="tab"><thead><tr><sc-for list="{{{{ z.kopf }}}}" as="b"><th scope="col" class="hilfe">{{{{ b.t }}}}</th></sc-for></tr></thead><tbody><sc-for list="{{{{ z.z }}}}" as="b"><tr><sc-for list="{{{{ b.c }}}}" as="c"><td>{{{{ c.t }}}}</td></sc-for></tr></sc-for></tbody></table></div></sc-if>
</sc-for></section></sc-for>'''}
t=open('vorlage.html').read()
t=t.replace('[[LOGOZ]]',LZ).replace('[[LOGO]]',f'<div class="logo">{LZ}Jobfinder</div>').replace('[[OBEN]]',f'<header class="oben"><div class="logo">{LZ}Jobfinder</div><button class="avatar" aria-label="Konto öffnen" onClick="{{{{ kontoAuf }}}}">EB</button></header>')
for _ in 1,2: t=re.sub(r'\[\[([A-Z]+):(\w+)\]\]',lambda m:M[m[1]](m[2]),t)
t=re.sub(r'\[\[(\w+)\]\]',lambda m:ic(m[1]),t)
t=t.replace('/*DATEN*/',open('daten.js').read()).replace('/*LOGIK*/',open('logik.js').read()).replace('/*CSS*/',open('stil.css').read())
open('project/Main.dc.html','w').write(t);print(len(t))
