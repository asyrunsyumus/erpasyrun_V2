import{u as d,j as a,L as m}from"./app-CjDh7OIG.js";import{c as n}from"./utils-CxZLpwKy.js";import{c as t}from"./createLucideIcon-BcVlDFNf.js";import{A as u}from"./app-layout-BO87ZBGK.js";import{S as h,a as x}from"./layout-BTz1Evuy.js";import"./erp-layout-C3uFVerj.js";import"./printer-D0NXG1Gk.js";import"./erp-CwKliVlg.js";import"./index-BSKbUeEW.js";/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const k=[["rect",{width:"20",height:"14",x:"2",y:"3",rx:"2",key:"48i651"}],["line",{x1:"8",x2:"16",y1:"21",y2:"21",key:"1svkeh"}],["line",{x1:"12",x2:"12",y1:"17",y2:"21",key:"vw1qmm"}]],g=t("Monitor",k);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const y=[["path",{d:"M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z",key:"a7tn18"}]],b=t("Moon",y);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const j=[["circle",{cx:"12",cy:"12",r:"4",key:"4exip2"}],["path",{d:"M12 2v2",key:"tus03m"}],["path",{d:"M12 20v2",key:"1lh1kg"}],["path",{d:"m4.93 4.93 1.41 1.41",key:"149t6j"}],["path",{d:"m17.66 17.66 1.41 1.41",key:"ptbguv"}],["path",{d:"M2 12h2",key:"1t8f8n"}],["path",{d:"M20 12h2",key:"1q8mjw"}],["path",{d:"m6.34 17.66-1.41 1.41",key:"1m8zz5"}],["path",{d:"m19.07 4.93-1.41 1.41",key:"1shlcs"}]],f=t("Sun",j);function N({className:i="",...r}){const{appearance:s,updateAppearance:l}=d(),o=[{value:"light",icon:f,label:"Terang"},{value:"dark",icon:b,label:"Gelap"},{value:"system",icon:g,label:"Ikuti perangkat"}];return a.jsx("div",{className:n("inline-flex gap-1 rounded-lg bg-neutral-100 p-1 dark:bg-neutral-800",i),...r,children:o.map(({value:e,icon:p,label:c})=>a.jsxs("button",{onClick:()=>l(e),className:n("flex items-center rounded-md px-3.5 py-1.5 transition-colors",s===e?"bg-white shadow-xs dark:bg-neutral-700 dark:text-neutral-100":"text-neutral-500 hover:bg-neutral-200/60 hover:text-black dark:text-neutral-400 dark:hover:bg-neutral-700/60"),children:[a.jsx(p,{className:"-ml-1 h-4 w-4"}),a.jsx("span",{className:"ml-1.5 text-sm",children:c})]},e))})}function P(){return a.jsxs(u,{children:[a.jsx(m,{title:"Tampilan"}),a.jsx(h,{title:"Tampilan",description:"Pilih tema terang, gelap, atau ikuti pengaturan perangkat Anda.",aside:a.jsxs(x,{title:"Kapan dipakai?",children:[a.jsxs("p",{children:[a.jsx("b",{className:"text-ink font-medium",children:"Terang"})," nyaman di ruangan terang dan saat mencetak."]}),a.jsxs("p",{children:[a.jsx("b",{className:"text-ink font-medium",children:"Gelap"})," lebih lembut di mata saat malam atau di ruangan redup."]}),a.jsxs("p",{children:[a.jsx("b",{className:"text-ink font-medium",children:"Ikuti perangkat"})," berganti sendiri sesuai pengaturan HP atau komputer Anda."]}),a.jsx("p",{className:"text-ink-3",children:"Pilihan ini hanya berlaku di perangkat ini dan tidak mengubah tampilan orang lain."})]}),children:a.jsx(N,{})})]})}export{P as default};
