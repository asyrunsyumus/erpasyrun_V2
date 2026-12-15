import{u as d,j as e,L as m}from"./app-Bt2kxgCj.js";import{c as n}from"./utils-Ypxhw9kO.js";import{c as a}from"./createLucideIcon-DA8s32so.js";import{A as u,S as h}from"./layout-DLbTmjAv.js";import"./erp-layout-DoB2-WST.js";import"./printer-DP4yPgjJ.js";import"./erp-BHqRt4Yg.js";import"./index-CNDYBIVL.js";/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const x=[["rect",{width:"20",height:"14",x:"2",y:"3",rx:"2",key:"48i651"}],["line",{x1:"8",x2:"16",y1:"21",y2:"21",key:"1svkeh"}],["line",{x1:"12",x2:"12",y1:"17",y2:"21",key:"vw1qmm"}]],k=a("Monitor",x);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const y=[["path",{d:"M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z",key:"a7tn18"}]],g=a("Moon",y);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const b=[["circle",{cx:"12",cy:"12",r:"4",key:"4exip2"}],["path",{d:"M12 2v2",key:"tus03m"}],["path",{d:"M12 20v2",key:"1lh1kg"}],["path",{d:"m4.93 4.93 1.41 1.41",key:"149t6j"}],["path",{d:"m17.66 17.66 1.41 1.41",key:"ptbguv"}],["path",{d:"M2 12h2",key:"1t8f8n"}],["path",{d:"M20 12h2",key:"1q8mjw"}],["path",{d:"m6.34 17.66-1.41 1.41",key:"1m8zz5"}],["path",{d:"m19.07 4.93-1.41 1.41",key:"1shlcs"}]],j=a("Sun",b);function f({className:r="",...o}){const{appearance:i,updateAppearance:s}=d(),c=[{value:"light",icon:j,label:"Terang"},{value:"dark",icon:g,label:"Gelap"},{value:"system",icon:k,label:"Ikuti perangkat"}];return e.jsx("div",{className:n("inline-flex gap-1 rounded-lg bg-neutral-100 p-1 dark:bg-neutral-800",r),...o,children:c.map(({value:t,icon:l,label:p})=>e.jsxs("button",{onClick:()=>s(t),className:n("flex items-center rounded-md px-3.5 py-1.5 transition-colors",i===t?"bg-white shadow-xs dark:bg-neutral-700 dark:text-neutral-100":"text-neutral-500 hover:bg-neutral-200/60 hover:text-black dark:text-neutral-400 dark:hover:bg-neutral-700/60"),children:[e.jsx(l,{className:"-ml-1 h-4 w-4"}),e.jsx("span",{className:"ml-1.5 text-sm",children:p})]},t))})}function S(){return e.jsxs(u,{children:[e.jsx(m,{title:"Tampilan"}),e.jsx(h,{title:"Tampilan",description:"Pilih tema terang, gelap, atau ikuti pengaturan perangkat Anda.",children:e.jsx(f,{})})]})}export{S as default};
