// Writes the front page of the site, geocodio.github.io/yak/, as one HTML file. src/pages/index.astro serves it.
import {readFileSync, writeFileSync as w} from 'node:fs';
import {stories} from './slides.mjs';
import {day,tldr} from './page.html.mjs';
const r=(file,encoding)=>readFileSync(new URL(file,import.meta.url),encoding);
const site='https://geocodio.github.io/yak/';
const docs='/yak/docs/';
const font=(f,fam,wt)=>`@font-face{font-family:'${fam}';font-weight:${wt};font-display:swap;src:url(data:font/woff2;base64,${r('fonts/'+f+'.woff2','base64')}) format('woff2')}`;
// The contour lines of Yak's start screen (resources/js/lib/contour.ts), drawn once.
const ring=(R,c)=>{let p='';for(let i=0;i<90;i++){const a=i/90*Math.PI*2,k=1+1.2*(.07*Math.sin(2*a+1.3)+.045*Math.sin(4*a+.4)+.03*Math.sin(2*a+R*.006));p+=`${i?'L':'M'}${(c+R*1.25*k*Math.cos(a)).toFixed(0)} ${(c+R*.85*k*Math.sin(a)).toFixed(0)}`;}return p+'Z';};
const rings=`<svg width="0" height="0" style="position:absolute" aria-hidden="true"><symbol id="rings" viewBox="0 0 1600 1600">${Array.from({length:17},(_,i)=>`<path d="${ring(60+i*42,800)}" stroke-width="${i%5===4?1.8:1}" stroke-opacity="${(1-i*.035).toFixed(2)}"/>`).join('')}</symbol></svg>`;
const contour=`<svg class="contour" viewBox="0 0 1600 1600" aria-hidden="true"><use href="#rings"/></svg>`;
let seed=7;const rnd=()=>(seed=seed*16807%2147483647)/2147483647;
const stars=`<svg class="stars" viewBox="0 0 1200 190" preserveAspectRatio="xMidYMid slice" aria-hidden="true">${Array.from({length:70},()=>`<circle cx="${(rnd()*1200).toFixed(0)}" cy="${(rnd()*175).toFixed(0)}" r="${(.6+rnd()*1.2).toFixed(1)}" opacity="${(.35+rnd()*.6).toFixed(2)}"/>`).join('')}</svg>`;
const S=Object.fromEntries(stories.map(s=>[s.id,s]));
// Yaks are drawn here too, so the page has them before any script runs.
class Element { constructor(tag){this.tag=tag;this.attributes={};this.children=[];this.innerHTML='';} setAttribute(k,v){this.attributes[k]=String(v);} append(...n){n.forEach(x=>{x.parent=this;this.children.push(x);});} toString(){return `<${this.tag}${Object.entries(this.attributes).map(([k,v])=>` ${k}="${v}"`).join('')}>${this.innerHTML}${this.children.join('')}</${this.tag}>`;} }
globalThis.document={createElementNS:(_,t)=>new Element(t)};globalThis.matchMedia=()=>({matches:false});globalThis.requestAnimationFrame=()=>0;
const character='../../docs/brand/character/';
await import(character+'yak.js');await import(character+'variations.js');await import('./yaks.js');
let drawn=0;const draw=name=>{const e=new Element('svg'),y=new globalThis.Yak(e),v=globalThis.YAK_VARIATIONS[name];y.wake=()=>{};if(v){y.dress(v.parts);y.pose(v.pose);}else y.mood({asleep:true});y.advance(3);const k='still'+ ++drawn;return `${e.innerHTML}${e.children.join('')}`.replace(/yak\d+/g,k);};
const art=h=>h.replace(/(data-yak="([\w-]+)"[^>]*>)<\/svg>/g,(_,a,n)=>a+draw(n)+'</svg>').replace('{{ufo}}',`data:image/webp;base64,${r('img/ufo.webp','base64')}`);
const asks=s=>s?`<ul class="asks" data-yak-id="band-${s.id}-questions">${s.slides.map((x,i)=>`<li><button type="button" data-open="${s.id}" data-at="${i}" data-yak-id="ask-${s.id}-${i+1}"><span>${x.q}</span></button></li>`).join('')}</ul>`:'';
const part=d=>{const s=S[d.id],h=d.hero?'h1':'h2';
 return `<section class="part ${d.hero?'hero':d.look}" id="about-${d.id}" data-at-time="${d.at}" data-yak-id="band-${d.id}">${d.hero?contour:d.id==='observations'?stars:''}<div class="wrap"><div class="say">${d.hero?'':`<p class="clock" data-yak-id="band-${d.id}-time"><time>${d.at}</time>${d.soon?'<span class="soon">Coming soon</span>':''}</p>`}<${h} data-yak-id="band-${d.id}-title">${d.title}</${h}><p class="tale" data-yak-id="band-${d.id}-text">${d.text}</p></div><div class="toy" data-toy data-yak-id="band-${d.id}-toy">${art(d.toy).replace(/\{\{asks:(\w+)\}\}/g,(_,n)=>asks(S[n]))}</div>${asks(s)}</div></section>`;};
const slide=(s,x,i)=>{const id=`slide-${s.id}-${i+1}`;return `<article class="slide" hidden data-yak-id="${id}" data-story="${s.id}" data-name="${s.name}" data-q="${x.q}"><div class="txt"><h2 tabindex="-1" data-yak-id="${id}-title">${x.q}</h2><p class="lead">${x.title}</p><p data-yak-id="${id}-text">${x.text}</p>${x.hood?`<details class="hood" data-yak-id="${id}-hood"><summary>Under the hood</summary><p>${x.hood}</p></details>`:''}</div><div class="show" data-yak-id="${id}-picture"><div class="pic">${x.scene}</div></div></article>`;};
const mark=r('mark-face.svg','utf8').replace(/<\?xml.*?\?>/,'').replace('<svg','<svg aria-hidden="true"');
const html=`<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>How Yak works</title>
<meta name="description" content="Build whole features with Yak, started there or on your laptop: one feature, from the first prompt to the merge. How Yak works, by example.">
<link rel="canonical" href="${site}"><link rel="icon" href="/yak/favicon.png"><meta property="og:title" content="How Yak works"><meta property="og:url" content="${site}"><meta property="og:image" content="${site}og-image.png"><meta name="twitter:card" content="summary_large_image">
<style>${[400,500,600].map(k=>font('sans'+k,'IBM Plex Sans',k)).join('')}${font('mono400','IBM Plex Mono',400)}${font('jb800','JetBrains Mono',800)}
${r('page.css','utf8')}</style></head><body>${rings}
<header class="nav" data-yak-id="nav"><a class="word" href="#about-channels" aria-label="Yak, back to the top">${mark}Yak</a><nav aria-label="Topics">${day.slice(1).filter(d=>d.nav).map(d=>`<a href="#about-${d.id}" data-nav="${d.id}" data-yak-id="nav-${d.id}">${d.nav}</a>`).join('')}</nav><time data-clock aria-hidden="true" data-yak-id="nav-clock">10:41</time><a class="docs" href="${docs}" data-yak-id="nav-docs">Docs</a></header>
<main>${[part(day[0]),art(tldr),...day.slice(1).map(part)].join('\n')}
<section class="bye" data-yak-id="bye"><div class="wrap">${art('<svg class="yak " data-yak="barber" viewBox="-50 -106 100 112" aria-hidden="true"></svg>')}<div><h2 data-yak-id="bye-title">Got a yak to shave?</h2><p data-yak-id="bye-text">Open a thread, or beam one up from your laptop. Start with the part you like least.</p><p class="links"><a class="go" href="${docs}" data-yak-id="footer-docs">Read the docs</a><a class="tool" href="https://github.com/geocodio/yak" data-yak-id="nav-github">Yak on GitHub</a></p></div></div></section></main>
<footer class="wrap fine" data-yak-id="footer"><p data-yak-id="note">The features and limits come from Yak’s docs and code, and an installation can change the limits. The shop and its day are made up.</p></footer>
<div class="player" role="dialog" aria-modal="true" aria-label="Questions about Yak" data-yak-id="player"><div class="head" data-yak-id="player-head"><b></b><div class="segs"></div><button type="button" class="plain-btn" data-close>Close</button></div><div class="stage">${stories.flatMap(s=>s.slides.map((x,i)=>slide(s,x,i))).join('\n')}</div><div class="foot" data-yak-id="player-foot"><button type="button" class="plain-btn" data-back>Back</button><button type="button" class="go" data-next></button></div></div>
<script>${r(character+'yak.js','utf8')}
${r(character+'variations.js','utf8')}
${r('yaks.js','utf8')}</script>
<script>${r('page.js','utf8')}</script></body></html>`;
if (/—/.test(JSON.stringify([stories,day,tldr]))) throw new Error('em dash');
w(new URL('how-yak-works.html',import.meta.url),html);console.log(stories.flatMap(s=>s.slides).length,'slides',(html.length/1024|0)+'KB');
