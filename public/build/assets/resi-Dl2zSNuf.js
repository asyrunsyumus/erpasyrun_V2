const __vite__mapDeps=(i,m=__vite__mapDeps,d=(m.f||(m.f=["assets/pdf.worker.min-D9vq9pr9.js","assets/app-YYvfUfh1.js","assets/app-De_5twhg.css"])))=>i.map(i=>d[i]);
import{_ as y}from"./app-YYvfUfh1.js";const d=new Map;function p(n,t=.88){return new Promise((e,a)=>n.toBlob(l=>l?e(l):a(new Error("Gagal membuat gambar resi.")),"image/jpeg",t))}async function P(n){const t=await y(()=>import("./pdf.min-DkxsKcTY.js"),[]),e=globalThis;e.pdfjsWorker??(e.pdfjsWorker=await y(()=>import("./pdf.worker.min-D9vq9pr9.js"),__vite__mapDeps([0,1,2])));const a=t.getDocument({data:n}),l=await a.promise;try{const i=await l.getPage(1),r=i.getViewport({scale:2.2}),o=document.createElement("canvas");o.width=Math.ceil(r.width),o.height=Math.ceil(r.height);const f=o.getContext("2d");return f.fillStyle="#fff",f.fillRect(0,0,o.width,o.height),await i.render({canvasContext:f,viewport:r,canvas:o}).promise,await p(o)}finally{a.destroy()}}async function _(n){if(n.type==="image/jpeg")return n;const t=await createImageBitmap(n),e=document.createElement("canvas");e.width=t.width,e.height=t.height;const a=e.getContext("2d");return a.fillStyle="#fff",a.fillRect(0,0,e.width,e.height),a.drawImage(t,0,0),p(e)}function T(n){let t=d.get(n);return t||(t=(async()=>{const e=await fetch(`/orders/${n}/label`,{credentials:"same-origin"});if(!e.ok)throw new Error("Resi belum tersedia.");const a=await e.blob();return a.type.includes("pdf")||a.type==="application/octet-stream"?P(await a.arrayBuffer()):_(a)})(),t.catch(()=>d.delete(n)),d.set(n,t)),t}function j(n){d.delete(n)}function v(n,t){const e=URL.createObjectURL(n),a=document.createElement("a");a.href=e,a.download=t,document.body.appendChild(a),a.click(),a.remove(),setTimeout(()=>URL.revokeObjectURL(e),5e3)}async function C(n,t,e){var l;const a=new File([n],t,{type:"image/jpeg"});if((l=navigator.canShare)!=null&&l.call(navigator,{files:[a]}))try{return await navigator.share({files:[a],text:e}),!0}catch(i){if(i.name==="AbortError")return!0}return v(n,t),!1}const b=425.197,$=283.465,h=1500,g=1e3;async function E(n){const t=await createImageBitmap(n),e=t.height>t.width,a=e?t.height:t.width,l=e?t.width:t.height,i=Math.min(h/a,g/l),r=document.createElement("canvas");r.width=h,r.height=g;const o=r.getContext("2d");return o.fillStyle="#fff",o.fillRect(0,0,h,g),o.translate(h/2,g/2),e&&o.rotate(-Math.PI/2),o.drawImage(t,-t.width*i/2,-t.height*i/2,t.width*i,t.height*i),new Uint8Array(await(await p(r,.85)).arrayBuffer())}async function L(n){const t=new TextEncoder,e=[],a=[];let l=0;const i=c=>{const s=typeof c=="string"?t.encode(c):c;e.push(s),l+=s.length},r=(c,s)=>{a[c]=l,i(`${c} 0 obj
`),typeof s=="string"?i(s):s.forEach(i),i(`
endobj
`)},o=n.length;i(`%PDF-1.4
`),r(1,"<</Type/Catalog/Pages 2 0 R>>"),r(2,`<</Type/Pages/Kids[${n.map((c,s)=>`${3+3*s} 0 R`).join(" ")}]/Count ${o}>>`);for(let c=0;c<o;c++){const s=3+3*c,w=await E(n[c]);r(s,`<</Type/Page/Parent 2 0 R/MediaBox[0 0 ${b} ${$}]/Resources<</XObject<</Im0 ${s+2} 0 R>>>>/Contents ${s+1} 0 R>>`);const u=`q ${b} 0 0 ${$} 0 0 cm /Im0 Do Q`;r(s+1,`<</Length ${u.length}>>
stream
${u}
endstream`),r(s+2,[t.encode(`<</Type/XObject/Subtype/Image/Width ${h}/Height ${g}/ColorSpace/DeviceRGB/BitsPerComponent 8/Filter/DCTDecode/Length ${w.length}>>
stream
`),w,t.encode(`
endstream`)])}const f=3+3*o,R=l;let m=`xref
0 ${f}
0000000000 65535 f 
`;for(let c=1;c<f;c++)m+=`${String(a[c]).padStart(10,"0")} 00000 n 
`;return i(`${m}trailer
<</Size ${f}/Root 1 0 R>>
startxref
${R}
%%EOF`),new Blob(e,{type:"application/pdf"})}export{L as b,v as d,j as f,T as l,C as s};
