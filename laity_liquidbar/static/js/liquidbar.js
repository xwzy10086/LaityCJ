(function(){
'use strict';
// 前台底栏与后台效果预览共用本脚本：同一滑块/选中/图标切换逻辑，保证预览与前台同步
var iconMap={'ti-smart-home':'ti-home-filled','ti-home':'ti-home-filled','ti-category':'ti-category-filled','ti-circle-plus':'ti-circle-plus-filled','ti-compass':'ti-compass-filled','ti-user':'ti-user-filled','ti-message':'ti-message-filled','ti-bell':'ti-bell-filled','ti-heart':'ti-heart-filled','ti-star':'ti-star-filled','ti-search':'ti-search-filled','ti-bookmark':'ti-bookmark-filled'};
function makeIcon(type,value){
 if(type==='img'){var img=document.createElement('img');img.className='llb-icon-img';img.src=value;img.alt='';img.loading='lazy';return img;}
 if(type==='emoji'){var sp=document.createElement('span');sp.className='llb-icon-emoji';sp.setAttribute('aria-hidden','true');sp.textContent=value;return sp;}
 var i=document.createElement('i');i.className='ti '+value;return i;
}
function setIcon(item,on){
 var wrap=item.querySelector('[data-llb-icon-wrap]');if(!wrap)return;
 var type=item.getAttribute('data-llb-icon-type')||'ti';
 var value=item.getAttribute('data-llb-icon-value')||'ti-compass';
 var aType=item.getAttribute('data-llb-icon-active-type')||'';
 var aValue=item.getAttribute('data-llb-icon-active-value')||'';
 if(on){
  if(aType&&aValue){type=aType;value=aValue;}
  else if(type==='ti'&&iconMap[value])value=iconMap[value];
 }
 var cur=wrap.querySelector('i,img,.llb-icon-emoji');
 // 图标没变就不换节点：点击处理里换掉被点图标会让点击目标脱离文档，
 // 核心 htmx 直接绑在链接上不受影响，但其他脚本在 document 上靠 closest 找链接会落空
 if(cur){
  if(type==='ti'&&cur.tagName==='I'&&cur.className==='ti '+value)return;
  if(type==='img'&&cur.tagName==='IMG'&&cur.getAttribute('src')===value)return;
  if(type==='emoji'&&cur.classList.contains('llb-icon-emoji')&&cur.textContent===value)return;
 }
 var next=makeIcon(type,value);
 if(cur)wrap.replaceChild(next,cur);else wrap.insertBefore(next,wrap.firstChild);
}
function routeKey(p){
 var s=String(p||'').split('#')[0];
 var q=s.indexOf('?');
 if(q>-1){s=/\.htm/i.test(s.substring(q))?s.substring(q+1):s.substring(0,q);}
 s=s.substring(s.lastIndexOf('/')+1);
 return s.replace(/\.html?$/i,'').replace(/\.php$/i,'');
}
// 当前路由归属别名：版块详情/帖子归版块，个人中心子页/用户主页归我的，发现子页归发现
function aliasKeys(cur){
 var out=[cur];
 if(/^forum-\d/.test(cur)||/^thread-\d/.test(cur))out.push('forums','forum','index','');
 if(/^(thread-create|post-create|post-update)(-|$)/.test(cur))out.push('thread-create','create');
 if(/^my(-|$)/.test(cur)||/^user-\d/.test(cur))out.push('my');
 if(cur==='discover')out.push('more');
 if(cur==='more')out.push('discover');
 if(cur===''||cur==='index')out.push('','index');
 return out;
}
function isBoostItem(it){
 return it.getAttribute('hx-boost')==='true';
}
// 是否站内页面项：外链/锚点/mailto/tel 等不是当前页，选中判定与滑块落点都不能算到它们头上
// （外链 routeKey 会截出末段与当前路由撞名、锚点截出空串与首页撞名，排在前面就会误选中）
function isPageItem(it){
 var href=it.getAttribute('href')||'';
 if(href.charAt(0)==='#')return false;
 try{
  var u=new URL(href,location.href);
  return (u.protocol==='http:'||u.protocol==='https:')&&u.origin===location.origin;
 }catch(e){return false;}
}
// 键盘避让（自有判定，不依赖核心 body.keyboard-active——该类在部分安卓浏览器会卡住不移除，
// v1.0.2 照搬核心 display:none 后点发帖底栏就一直消失）：
// 仅「可编辑元素聚焦 + 视觉视口比无键盘基线缩小 >150px」才滑出避让；
// 收起键盘/失焦/返回页面/旋转/换页任一信号都恢复，另有看门狗防事件丢失卡住。
function initKeyboardAvoid(bar){
 if(bar.hasAttribute('data-llb-preview')||bar.dataset.llbKbBound)return;
 bar.dataset.llbKbBound='1';
 var vv=window.visualViewport||null;
 var baseH=Math.max(window.innerHeight||0,vv?vv.height:0);
 var baseW=window.innerWidth||0;
 var timer=null,prevInset=0;
 // 按宽度记住无键盘时的全高：旋转回已知宽度直接用真值，不靠旧方向键盘高度估算
 var baseByWidth={};
 baseByWidth[baseW]=baseH;
 function screenCap(){
  // 布局高度不可能超过屏幕对应边：横屏短边、竖屏长边。
  // 旋转时用旧竖屏键盘高度估算横屏基线会高估，收键盘后 inset 仍 >150 卡住不恢复，靠此封顶。
  var sw=(window.screen&&window.screen.width)||0,sh=(window.screen&&window.screen.height)||0;
  if(!sw||!sh)return 0;
  var landscape=window.matchMedia&&window.matchMedia('(orientation:landscape)').matches;
  return landscape?Math.min(sw,sh):Math.max(sw,sh);
 }
 function isEditable(el){
  if(!el||el===document.body)return false;
  if(el.isContentEditable)return true;
  var tag=(el.tagName||'').toUpperCase();
  if(tag==='TEXTAREA'||tag==='SELECT')return true;
  if(tag!=='INPUT')return false;
  return !/^(button|submit|reset|checkbox|radio|file|hidden|image)$/i.test(el.type||'text');
 }
 function update(){
  var layoutH=window.innerHeight||0;
  var vvH=vv?vv.height:layoutH;
  var vvTop=vv?(vv.offsetTop||0):0;
  var scale=vv?(vv.scale||1):1;
  var coarse=window.matchMedia&&window.matchMedia('(pointer:coarse)').matches;
  var mayKeyboard=coarse||window.innerWidth<992;
  if(window.innerWidth!==baseW){
   // 旋转：已知宽度用记住的全高；未知才按旋转前键盘高度估算并以屏幕边长封顶，
   // 否则竖屏大键盘高度估出的横屏基线偏高，收键盘后仍误判键盘开着、底栏卡住不恢复
   baseW=window.innerWidth;
   if(baseByWidth[baseW])baseH=baseByWidth[baseW];
   else{
    baseH=vvH+(bar.classList.contains('llb-keyboard-open')?prevInset:0);
    var cap=screenCap();
    if(cap)baseH=Math.min(baseH,cap);
   }
   baseH=Math.max(baseH,layoutH);
  }
  if(!mayKeyboard||scale>1.05||!isEditable(document.activeElement)){
   // 无键盘状态：刷新基线（浏览器栏收放后高度变化以最新为准），底栏必恢复
   baseH=Math.max(layoutH,vvH);prevInset=0;
   baseByWidth[baseW]=baseH;
   bar.classList.remove('llb-keyboard-open');
   return;
  }
  // 聚焦中视口涨过基线（收键盘/浏览器栏收起露出全高）：基线只升不降，防旋转后基线被侵蚀
  if(vvH>baseH){baseH=vvH;baseByWidth[baseW]=baseH;}
  // 安卓 resizes-content 时 innerHeight 也会跟着缩，用聚焦前基线比； iOS 用布局-视觉差并扣 offsetTop
  var inset=Math.max(baseH-vvH,layoutH-vvH-vvTop);
  if(inset>150)prevInset=inset;
  bar.classList.toggle('llb-keyboard-open',inset>150);
 }
 function schedule(){
  if(timer)clearTimeout(timer);
  timer=setTimeout(update,50);
  if(window.requestAnimationFrame)requestAnimationFrame(update);
 }
 document.addEventListener('focusin',schedule,true);
 document.addEventListener('focusout',function(){
  setTimeout(update,80);setTimeout(update,320);
 },true);
 if(vv){vv.addEventListener('resize',schedule);vv.addEventListener('scroll',schedule);}
 window.addEventListener('resize',schedule);
 window.addEventListener('orientationchange',function(){setTimeout(update,120);setTimeout(update,450);});
 window.addEventListener('pageshow',schedule);
 document.addEventListener('visibilitychange',schedule);
 document.addEventListener('htmx:after:swap',schedule);
 // 看门狗：避让中每 500ms 复核，键盘已收但事件丢失也不会一直消失
 setInterval(function(){if(bar.classList.contains('llb-keyboard-open'))update();},500);
 update();
}
// 液态玻璃引擎（v1.1.0，自有实现；思路借鉴开源 Liquid Glass WebGL 移植版
// https://glass.mt512.qzz.io/ 的胶囊 SDF 折射/色散/边缘高光，原版为 Kotlin Android 应用）：
// 1) 真折射：胶囊有向距离场生成位移图，SVG 位移滤镜作用于真实 backdrop，
//    红/绿/蓝三通道以不同强度位移再合成，边缘出现色散、中心保持平整清晰；
//    仅 Chromium 系支持 backdrop 引用 SVG 滤镜，其他浏览器自动保留原毛玻璃。
// 2) WebGL 高光层：小画布只画边缘镜面高光/色散描边/触摸流光，静止停帧、
//    DPR 封顶，WebGL 不可用或上下文丢失时移除画布降级毛玻璃，不影响底栏功能。
var llbGlassSeq=0;
function llbSdRoundBox(px,py,hx,hy,r){
 var qx=Math.abs(px)-(hx-r),qy=Math.abs(py)-(hy-r);
 var ax=Math.max(qx,0),ay=Math.max(qy,0);
 return Math.sqrt(ax*ax+ay*ay)+Math.min(Math.max(qx,qy),0)-r;
}
function llbDisplacementMap(w,h){
 var c=document.createElement('canvas');c.width=w;c.height=h;
 var ctx=c.getContext('2d');if(!ctx)return '';
 var img=ctx.createImageData(w,h),data=img.data;
 var hx=w/2,hy=h/2,r=Math.min(hy,hx)-1;
 var depth=Math.max(7,Math.min(h*0.34,22)),eps=1.5;
 for(var y=0;y<h;y++){
  for(var x=0;x<w;x++){
   var px=x+0.5-hx,py=y+0.5-hy;
   var d=llbSdRoundBox(px,py,hx-1,hy-1,r);
   var t=Math.max(0,Math.min(1,-d/depth));
   var edge=1-t;
   // G2 式平滑弯曲：边缘最强、向中心连续衰减到零，不出现硬折线
   var bend=Math.sin(edge*Math.PI/2);bend*=bend;
   var gx=llbSdRoundBox(px+eps,py,hx-1,hy-1,r)-llbSdRoundBox(px-eps,py,hx-1,hy-1,r);
   var gy=llbSdRoundBox(px,py+eps,hx-1,hy-1,r)-llbSdRoundBox(px,py-eps,hx-1,hy-1,r);
   var gl=Math.sqrt(gx*gx+gy*gy)||1;gx/=gl;gy/=gl;
   var i=(y*w+x)*4;
   // 位移指向胶囊内侧：边缘内容被透镜拉向中心，呈放大弯折感
   data[i]=Math.round(128-gx*bend*92);
   data[i+1]=Math.round(128-gy*bend*92);
   data[i+2]=128;data[i+3]=255;
  }
 }
 ctx.putImageData(img,0,0);
 try{return c.toDataURL('image/png');}catch(e){return '';}
}
function llbSvgEl(tag,attrs){
 var el=document.createElementNS('http://www.w3.org/2000/svg',tag);
 for(var k in attrs)el.setAttribute(k,attrs[k]);
 return el;
}
function initGlass(bar,preview){
 var reduced=window.matchMedia&&window.matchMedia('(prefers-reduced-motion: reduce)').matches;
 var ua=navigator.userAgent||'';
 var chromium=/Chrom(e|ium)\//.test(ua)||/Edg\//.test(ua)||/OPR\//.test(ua);
 var filterId='llb-refract-'+(++llbGlassSeq);
 var svg=null,glCanvas=null,gl=null,prog=null,uni={},raf=0,energy=0,touchX=0.5,touchY=0.5,lastW=0,lastH=0,dead=false;
 function barSize(){
  var r=bar.getBoundingClientRect();
  return {w:Math.max(2,Math.round(r.width)),h:Math.max(2,Math.round(r.height))};
 }
 function buildFilter(){
  if(!chromium||!window.CSS||!CSS.supports||!CSS.supports('backdrop-filter','blur(2px)'))return;
  var s=barSize();if(s.w<40||s.h<20)return;
  var map=llbDisplacementMap(s.w,s.h);if(!map)return;
  if(svg&&svg.parentNode)svg.parentNode.removeChild(svg);
  svg=llbSvgEl('svg',{width:'0',height:'0','aria-hidden':'true',style:'position:absolute;width:0;height:0;overflow:hidden'});
  var defs=llbSvgEl('defs',{});
  var filter=llbSvgEl('filter',{id:filterId,x:'0',y:'0',width:String(s.w),height:String(s.h),
   filterUnits:'userSpaceOnUse',primitiveUnits:'userSpaceOnUse','color-interpolation-filters':'sRGB'});
  filter.appendChild(llbSvgEl('feImage',{href:map,x:'0',y:'0',width:String(s.w),height:String(s.h),
   preserveAspectRatio:'none',result:'llbMap'}));
  // 色散：三通道位移强度略不同（蓝光折射更强），边缘红蓝描边、中心无色偏
  var chans=[['R',1.04,'1 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 1 0'],
             ['G',1.0,'0 0 0 0 0 0 1 0 0 0 0 0 0 0 0 0 0 0 1 0'],
             ['B',0.96,'0 0 0 0 0 0 0 0 0 0 0 0 1 0 0 0 0 0 1 0']];
  chans.forEach(function(ch){
   filter.appendChild(llbSvgEl('feDisplacementMap',{in:'SourceGraphic',in2:'llbMap',
    scale:String((19*ch[1]).toFixed(1)),xChannelSelector:'R',yChannelSelector:'G',result:'llbD'+ch[0]}));
   filter.appendChild(llbSvgEl('feColorMatrix',{in:'llbD'+ch[0],type:'matrix',values:ch[2],result:'llbC'+ch[0]}));
  });
  filter.appendChild(llbSvgEl('feBlend',{in:'llbCR',in2:'llbCG',mode:'screen',result:'llbCRG'}));
  filter.appendChild(llbSvgEl('feBlend',{in:'llbCRG',in2:'llbCB',mode:'screen'}));
  defs.appendChild(filter);svg.appendChild(defs);
  document.body.appendChild(svg);
  var bf='url(#'+filterId+') blur(calc(var(--llb-blur) * 0.42)) saturate(148%) brightness(1.04)';
  bar.style.webkitBackdropFilter=bf;
  bar.style.backdropFilter=bf;
  bar.classList.add('llb-refract');
 }
 var VERT='attribute vec2 p;varying vec2 v;void main(){v=p*0.5+0.5;gl_Position=vec4(p,0.0,1.0);}';
 var FRAG=[
  'precision mediump float;',
  'varying vec2 v;',
  'uniform vec2 uSize;uniform float uTouchX;uniform float uTouchY;uniform float uEnergy;uniform float uDark;uniform float uAlpha;',
  'float sdBox(vec2 p,vec2 b,float r){vec2 q=abs(p)-b+r;return length(max(q,0.0))+min(max(q.x,q.y),0.0)-r;}',
  'void main(){',
  ' vec2 px=v*uSize;vec2 c=uSize*0.5;vec2 p=px-c;',
  ' float r=min(c.y,c.x)-1.0;',
  ' float d=sdBox(p,c-1.0,r);',
  ' if(d>0.5)discard;',
  ' float e=1.5;',
  ' vec2 g=vec2(sdBox(p+vec2(e,0.0),c-1.0,r)-sdBox(p-vec2(e,0.0),c-1.0,r),',
  '             sdBox(p+vec2(0.0,e),c-1.0,r)-sdBox(p-vec2(0.0,e),c-1.0,r));',
  ' g=normalize(g+vec2(0.0001));',
  ' float inside=-d;',
  ' float rim=exp(-pow((inside-1.8)/3.4,2.0));',
  ' float rimR=exp(-pow((inside-1.2)/3.6,2.0));',
  ' float rimB=exp(-pow((inside-3.0)/5.4,2.0));',
  ' vec2 light=normalize(vec2(-0.35,1.0));',
  ' float spec=pow(max(dot(g,light),0.0),3.0)*rim;',
  ' float bottom=pow(max(dot(g,normalize(vec2(0.2,-1.0))),0.0),2.0)*rim*0.35;',
  ' vec2 tp=vec2(uTouchX*uSize.x,(1.0-uTouchY)*uSize.y);',
  ' float sheen=exp(-pow(length(px-tp)/max(uSize.x*0.34,40.0),2.0))*uEnergy;',
  ' vec3 col=vec3(rimR,rim,rimB)*vec3(1.0,0.99,1.04)*0.16;',
  ' col+=vec3(1.0)*spec*0.55+vec3(0.75,0.86,1.0)*bottom+vec3(1.0,0.98,0.94)*sheen*0.45;',
  ' float a=clamp(spec*0.55+rim*0.18+bottom*0.25+sheen*0.30,0.0,0.80);',
  ' a*=mix(0.75,1.0,uDark)*(0.55+uAlpha);',
  ' gl_FragColor=vec4(col*a,a);',
  '}'
 ].join('\n');
 function compile(type,src){
  var sh=gl.createShader(type);gl.shaderSource(sh,src);gl.compileShader(sh);
  if(!gl.getShaderParameter(sh,gl.COMPILE_STATUS)){gl.deleteShader(sh);return null;}
  return sh;
 }
 function setupGL(){
  glCanvas=document.createElement('canvas');
  glCanvas.className='llb-gl';glCanvas.setAttribute('aria-hidden','true');
  var pill=bar.querySelector('.llb-pill');
  if(pill)bar.insertBefore(glCanvas,pill);else bar.insertBefore(glCanvas,bar.firstChild);
  glCanvas.addEventListener('webglcontextlost',function(e){
   e.preventDefault();dead=true;stopLoop();
   if(glCanvas.parentNode)glCanvas.parentNode.removeChild(glCanvas);
   bar.classList.add('llb-no-gl');
  });
  try{gl=glCanvas.getContext('webgl',{alpha:true,antialias:false,depth:false,stencil:false,powerPreference:'low-power'});}catch(e){gl=null;}
  if(!gl){dead=true;if(glCanvas.parentNode)glCanvas.parentNode.removeChild(glCanvas);bar.classList.add('llb-no-gl');return;}
  var vs=compile(gl.VERTEX_SHADER,VERT),fs=compile(gl.FRAGMENT_SHADER,FRAG);
  if(!vs||!fs){dead=true;if(glCanvas.parentNode)glCanvas.parentNode.removeChild(glCanvas);bar.classList.add('llb-no-gl');return;}
  prog=gl.createProgram();gl.attachShader(prog,vs);gl.attachShader(prog,fs);gl.linkProgram(prog);
  if(!gl.getProgramParameter(prog,gl.LINK_STATUS)){dead=true;if(glCanvas.parentNode)glCanvas.parentNode.removeChild(glCanvas);bar.classList.add('llb-no-gl');return;}
  gl.useProgram(prog);
  var buf=gl.createBuffer();gl.bindBuffer(gl.ARRAY_BUFFER,buf);
  gl.bufferData(gl.ARRAY_BUFFER,new Float32Array([-1,-1,1,-1,-1,1,1,1]),gl.STATIC_DRAW);
  var loc=gl.getAttribLocation(prog,'p');
  gl.enableVertexAttribArray(loc);gl.vertexAttribPointer(loc,2,gl.FLOAT,false,0,0);
  ['uSize','uTouchX','uTouchY','uEnergy','uDark','uAlpha'].forEach(function(n){uni[n]=gl.getUniformLocation(prog,n);});
  gl.enable(gl.BLEND);gl.blendFunc(gl.ONE,gl.ONE_MINUS_SRC_ALPHA);
  bar.classList.add('llb-gl-on');
 }
 // 高光画布与 shine 是滚动容器里的绝对定位层，横滚后会留在内容起点、右侧露出无高光区，跟随 scrollLeft 平移
 var shineEl=bar.querySelector('.llb-shine');
 function syncLayers(){
  var x=bar.scrollLeft||0,t=x?'translateX('+x+'px)':'';
  if(glCanvas)glCanvas.style.transform=t;
  if(shineEl)shineEl.style.transform=t;
 }
 bar.addEventListener('scroll',syncLayers,{passive:true});
 function draw(){
  syncLayers();
  if(dead||!gl||!prog)return;
  var s=barSize();
  var dpr=Math.min(window.devicePixelRatio||1,(navigator.connection&&navigator.connection.saveData)?1:1.5);
  var w=Math.round(s.w*dpr),h=Math.round(s.h*dpr);
  if(glCanvas.width!==w||glCanvas.height!==h){glCanvas.width=w;glCanvas.height=h;}
  gl.viewport(0,0,w,h);
  gl.clearColor(0,0,0,0);gl.clear(gl.COLOR_BUFFER_BIT);
  var cs=getComputedStyle(bar);
  var alpha=parseFloat(cs.getPropertyValue('--llb-alpha'))||0.3;
  var dark=document.documentElement.getAttribute('data-bs-theme')==='dark'?1:0;
  gl.uniform2f(uni.uSize,s.w,s.h);
  gl.uniform1f(uni.uTouchX,touchX);gl.uniform1f(uni.uTouchY,touchY);
  gl.uniform1f(uni.uEnergy,reduced?0:energy);
  gl.uniform1f(uni.uDark,dark);gl.uniform1f(uni.uAlpha,alpha);
  gl.drawArrays(gl.TRIANGLE_STRIP,0,4);
 }
 function stopLoop(){if(raf){cancelAnimationFrame(raf);raf=0;}}
 function loop(){
  raf=0;if(dead||document.hidden)return;
  energy*=0.95;
  draw();
  if(energy>0.012)raf=requestAnimationFrame(loop);
  else{energy=0;draw();}
 }
 function pulse(x,y,amount){
  if(dead)return;
  if(typeof x==='number')touchX=Math.max(0,Math.min(1,x));
  if(typeof y==='number')touchY=Math.max(0,Math.min(1,y));
  energy=Math.min(1,Math.max(energy,amount||0.85));
  if(reduced){draw();return;}
  if(!raf&&!document.hidden)raf=requestAnimationFrame(loop);
 }
 buildFilter();
 setupGL();
 draw();
 var resizeTimer=null;
 function onResize(){
  var s=barSize();
  if(Math.abs(s.w-lastW)<=1&&Math.abs(s.h-lastH)<=1){draw();return;}
  lastW=s.w;lastH=s.h;
  clearTimeout(resizeTimer);
  resizeTimer=setTimeout(function(){buildFilter();draw();},120);
 }
 var s0=barSize();lastW=s0.w;lastH=s0.h;
 if(window.ResizeObserver)new ResizeObserver(onResize).observe(bar);
 window.addEventListener('resize',onResize);
 window.addEventListener('orientationchange',function(){setTimeout(onResize,150);});
 // 切后台时停帧；回来若流光能量还没衰减完要续上循环，否则高光冻在半亮状态一直不消
 document.addEventListener('visibilitychange',function(){
  if(document.hidden)stopLoop();
  else if(energy>0.012&&!reduced&&!dead&&!raf)raf=requestAnimationFrame(loop);
  else draw();
 });
 // 后台拖滑杆改 --llb-alpha/--llb-blur、站点切深色：高光层同步重绘（折射 blur 走 CSS 变量自动跟随）
 if(window.MutationObserver){
  new MutationObserver(function(){draw();}).observe(bar,{attributes:true,attributeFilter:['style','class']});
  new MutationObserver(function(){draw();}).observe(document.documentElement,{attributes:true,attributeFilter:['data-bs-theme']});
 }
 bar.addEventListener('pointerdown',function(e){
  var r=bar.getBoundingClientRect();
  pulse((e.clientX-r.left)/Math.max(r.width,1),(e.clientY-r.top)/Math.max(r.height,1),0.9);
 },true);
 if(!preview){
  var lastY=window.scrollY||0,scrollTick=false;
  window.addEventListener('scroll',function(){
   if(scrollTick||document.hidden)return;scrollTick=true;
   requestAnimationFrame(function(){
    scrollTick=false;
    var y=window.scrollY||0,dy=Math.abs(y-lastY);lastY=y;
    if(dy>4)pulse(touchX,0.5,Math.min(0.55,dy/260));
   });
  },{passive:true});
 }
 return {pulse:pulse,draw:draw};
}
function initBar(bar){
 if(!bar||bar.dataset.llbBound)return;
 bar.dataset.llbBound='1';
 var preview=bar.hasAttribute('data-llb-preview');
 var pill=bar.querySelector('.llb-pill');
 var items=Array.prototype.slice.call(bar.querySelectorAll('.llb-item'));
 if(!items.length)return;
 initKeyboardAvoid(bar);
 var glass=null;try{glass=initGlass(bar,preview);}catch(e){glass=null;}
 var reducedMotion=window.matchMedia&&window.matchMedia('(prefers-reduced-motion: reduce)').matches;
 // 流光层：拖动时跟随滑块的柔和高光带；水波层：松手吸附/点击时从目标项扩散的光晕
 var flow=document.createElement('span');flow.className='llb-flow';flow.setAttribute('aria-hidden','true');bar.appendChild(flow);
 var flowTimer=null;
 function flowAt(x,on){
  flow.style.transform='translateX('+(x-46)+'px)';
  flow.classList.toggle('llb-flow-on',!!on);
 }
 function flowPulse(item){
  if(reducedMotion||!item)return;
  flowAt(item.offsetLeft+item.offsetWidth/2,true);
  if(flowTimer)clearTimeout(flowTimer);
  flowTimer=setTimeout(function(){flow.classList.remove('llb-flow-on');},520);
 }
 function ripple(item){
  if(reducedMotion||!item)return;
  var r=document.createElement('span');r.className='llb-ripple';r.setAttribute('aria-hidden','true');
  r.style.left=(item.offsetLeft+item.offsetWidth/2)+'px';
  bar.appendChild(r);
  requestAnimationFrame(function(){r.classList.add('llb-ripple-on');});
  setTimeout(function(){if(r.parentNode)r.parentNode.removeChild(r);},780);
 }
 function iconPop(item){
  if(reducedMotion||!item)return;
  item.classList.remove('llb-pop');void item.offsetWidth;item.classList.add('llb-pop');
  setTimeout(function(){item.classList.remove('llb-pop');},620);
 }
 // 防御：外链/锚点/非 http 协议即使服务端漏判也不进 boost（本脚本在 defer 的 htmx 执行前运行，改属性来得及）
 if(!preview){
  items.forEach(function(it){
   if(!isBoostItem(it))return;
   try{
    var u=new URL(it.getAttribute('href')||'',location.href);
    if((u.protocol!=='http:'&&u.protocol!=='https:')||u.origin!==location.origin)it.setAttribute('hx-boost','false');
   }catch(e){it.setAttribute('hx-boost','false');}
  });
 }
 function movePill(item,animate){
  if(!pill)return;
  if(!item){bar.classList.remove('llb-ready');return;}
  if(!animate)bar.classList.remove('llb-ready');
  pill.style.width=item.offsetWidth+'px';
  pill.style.transform='translateX('+item.offsetLeft+'px)';
  if(!animate){void pill.offsetWidth;}
  bar.classList.add('llb-ready');
 }
 function ensureVisible(item){
  if(!item||bar.scrollWidth<=bar.clientWidth)return;
  var left=item.offsetLeft,right=left+item.offsetWidth;
  if(left<bar.scrollLeft)bar.scrollLeft=left-8;
  else if(right>bar.scrollLeft+bar.clientWidth)bar.scrollLeft=right-bar.clientWidth+8;
 }
 function activate(item,animate,fx){
  items.forEach(function(it){
   var on=it===item;
   it.classList.toggle('llb-active',on);
   if(on)it.setAttribute('aria-current','page');else it.removeAttribute('aria-current');
   setIcon(it,on);
  });
  movePill(item,animate);
  ensureVisible(item);
  if(fx&&item){ripple(item);iconPop(item);flowPulse(item);}
  if(glass&&animate&&item){var bw=bar.clientWidth||1;glass.pulse((item.offsetLeft+item.offsetWidth/2)/bw,0.5,0.8);}
 }
 function matchActive(){
  if(preview){activate(bar.querySelector('.llb-item.llb-active')||items[0],false);return;}
  var cur=routeKey(location.pathname+location.search);
  var keys=aliasKeys(cur);
  var best=null,bestScore=-1;
  items.forEach(function(it){
   if(!isPageItem(it))return;
   var route=(it.getAttribute('data-llb-route')||'').replace(/^\/+|\/+$/g,'');
   var cand=routeKey(route)||routeKey(it.getAttribute('href')||'');
   if(route===''||route==='/')cand='';
   var score=-1;
   keys.forEach(function(k,idx){
    if(cand===k)score=Math.max(score,1000-idx*10+cand.length);
    else if(k&&cand&&k.indexOf(cand+'-')===0)score=Math.max(score,500-idx*10+cand.length);
   });
   if(score>bestScore){bestScore=score;best=it;}
  });
  // 无归属项（如搜索/排行未配置进底栏）不硬选第一项，避免滑块误停主页；保留服务端选中态
  if(!best)best=bar.querySelector('.llb-item.llb-active');
  activate(best,true);
 }
 // 无刷新切换的 pending 锁：请求在途时忽略底栏后续点击，防连点/幽灵点击把已选中的主页覆盖成最后一项
 var pendingHref='',pendingTimer=null,fellBack=false,suppressClickUntil=0;
 function clearPending(){
  pendingHref='';bar.classList.remove('llb-loading');
  if(pendingTimer){clearTimeout(pendingTimer);pendingTimer=null;}
 }
 function fallback(href){
  if(fellBack||!href)return;
  fellBack=true;clearPending();
  window.location.assign(href);
 }
 // 该项链接就是当前页（与轻点回顶部同一口径）；拖动滑回别名选中项时靠它区分「已在该页」与「该跳转」
 function isCurrentItem(it){
  try{
   var u=new URL(it.getAttribute('href')||'',location.href);
   return u.origin===location.origin&&!u.hash&&((u.pathname===location.pathname&&u.search===location.search)||routeKey(u.pathname+u.search)===routeKey(location.pathname+location.search));
  }catch(err){return false;}
 }
 // 横滑松手后的吞没窗口只针对浏览器补发的那一下点击；新一次按下/按键说明是新操作，先解除，
 // 否则松手后 600ms 内紧接着的真点击会被误吞（实测拖完立刻点下一项没反应）
 bar.addEventListener('pointerdown',function(){suppressClickUntil=0;},true);
 bar.addEventListener('keydown',function(){suppressClickUntil=0;},true);
 items.forEach(function(it){
  it.addEventListener('click',function(e){
   // 拖动中第二指/键盘的真点击不能与拖动打架抢先跳转（松手合成 click 不受影响）
   if(e.isTrusted&&bar.classList.contains('llb-dragging')){e.preventDefault();e.stopImmediatePropagation();return;}
   // 横滑松手后浏览器补发的真点击要吞掉，跳转已由松手逻辑触发，避免点到按下处那项
   if(e.isTrusted&&Date.now()<suppressClickUntil){e.preventDefault();e.stopImmediatePropagation();return;}
   if(preview){e.preventDefault();activate(it,true,true);return;}
   // 修饰键/中键新开标签：不动画、不锁
   if(e.button!==0||e.metaKey||e.ctrlKey||e.shiftKey||e.altKey)return;
   var href=it.getAttribute('href')||'';
   if(pendingHref){
    // 在途请求未完成：吞掉后续底栏点击（含换页后同坐标的幽灵点击），不让它改道
    e.preventDefault();e.stopImmediatePropagation();return;
   }
   // 点当前页：不重复请求，回顶部即可
   if(isCurrentItem(it)){
    e.preventDefault();activate(it,true,true);
    window.scrollTo({top:0,behavior:'smooth'});
    return;
   }
   // 外链/锚点/mailto/tel：照常打开，但滑块不落到它上面（它不是当前页，回来后选中态还是错的）
   if(!isPageItem(it))return;
   activate(it,true,true);
   if(isBoostItem(it)&&typeof window.htmx!=='undefined'){
    fellBack=false;
    pendingHref=href;
    bar.classList.add('llb-loading');
    // 超时未完成回退整页跳转，绝不卡死在半切换状态
    pendingTimer=setTimeout(function(){fallback(href);},12000);
   }
   // htmx 未加载/整页项：不拦截，浏览器普通跳转（滑块已先行滑动）
  },true);
 });

 // 左右横滑拖动（v1.1.1）：按住底栏横滑，玻璃滑块跟手指实时移动并拉伸形变，
 // 滑过哪项高亮哪项，松手弹性吸附并跳转该项（无刷新/整页口径与轻点完全一致，
 // 因为松手走的就是该项的 click）；轻点不进拖动态，照常。后台预览同样可拖但不跳转。
 // touch-action:pan-y 让竖滑仍滚页面、横滑归底栏；overscroll 抑制横向链式滚动/返回手势。
 (function initDrag(){
  if(!pill||items.length<2)return;
  var drag=null,dragRaf=0,lastFrameT=0;
  function centers(){
   return items.map(function(it){return it.offsetLeft+it.offsetWidth/2;});
  }
  function nearest(x){
   var cs=centers(),best=items[0],bd=Infinity;
   cs.forEach(function(c,i){var d=Math.abs(c-x);if(d<bd){bd=d;best=items[i];}});
   return {item:best,dist:bd,cs:cs};
  }
  function highlight(item){
   items.forEach(function(it){
    var on=it===item;
    if(it.classList.contains('llb-active')!==on){it.classList.toggle('llb-active',on);setIcon(it,on);}
    if(on)it.setAttribute('aria-current','page');else it.removeAttribute('aria-current');
   });
  }
  function render(x,lag,vel){
   var cs=centers();
   var cx=Math.max(cs[0],Math.min(cs[cs.length-1],x));
   var near=nearest(cx);
   // 拉伸：手指与滑块的滞后距离越大、滑块速度越快拉得越长，纵向轻微压扁，液态惯性感
   var stretch=Math.min(30,Math.abs(lag)*0.24+Math.abs(vel)*1.1+near.dist*0.16);
   var w=near.item.offsetWidth+stretch;
   pill.style.width=w+'px';
   pill.style.transform='translateX('+(cx-w/2)+'px) scaleY('+(1-Math.min(0.14,stretch/260)).toFixed(3)+')';
   highlight(near.item);
   return near.item;
  }
  // 阻尼跟随：滑块不 1:1 僵硬贴手指，而是每帧向手指位置靠拢一截，略滞后形成液态惯性；
  // 手指停住滑块会自己滑到位，松手目标按手指位置判定，快滑松手也不会选错项
  function dragFrame(t){
   dragRaf=0;
   if(!drag||!drag.active)return;
   var dt=lastFrameT?Math.min(50,t-lastFrameT):16.7;lastFrameT=t;
   // 项多到溢出时手指贴边自动横滚：放在帧循环里，手指按住不动也持续滚得到屏幕外的项
   // （只在 pointermove 里滚的话，按住不动就停，实测贴边停 700ms 横滚量纹丝不动）
   var edgeScroll=false;
   if(bar.scrollWidth>bar.clientWidth&&typeof drag.lastClientX==='number'){
    var r=bar.getBoundingClientRect(),maxScroll=bar.scrollWidth-bar.clientWidth,delta=7*(dt/16.7);
    if(drag.lastClientX-r.left<30&&bar.scrollLeft>0){bar.scrollLeft=Math.max(0,bar.scrollLeft-delta);edgeScroll=bar.scrollLeft>0;}
    else if(r.right-drag.lastClientX<30&&bar.scrollLeft<maxScroll){bar.scrollLeft=Math.min(maxScroll,bar.scrollLeft+delta);edgeScroll=bar.scrollLeft<maxScroll;}
    if(edgeScroll||delta>0){
     var csE=centers();
     drag.targetX=Math.max(csE[0],Math.min(csE[csE.length-1],drag.lastClientX-r.left+bar.scrollLeft));
     drag.target=nearest(drag.targetX).item;
    }
   }
   var lag=drag.targetX-drag.currentX;
   var step=reducedMotion?lag:lag*(1-Math.pow(0.80,dt/16.7));
   drag.currentX+=step;
   render(drag.currentX,lag,step);
   flowAt(drag.currentX,true);
   if(glass)glass.pulse(Math.max(0,Math.min(1,(drag.currentX-bar.scrollLeft)/Math.max(bar.clientWidth,1))),0.5,0.55);
   if(Math.abs(drag.targetX-drag.currentX)>0.4||edgeScroll)dragRaf=requestAnimationFrame(dragFrame);
  }
  function queueDragFrame(){if(!dragRaf){lastFrameT=0;dragRaf=requestAnimationFrame(dragFrame);}}
  function endDrag(commit,e,silent){
   if(!drag)return;
   var wasDragging=drag.active,startActive=drag.startActive,target=drag.target;
   // 松手目标按松手位置判定：快滑时最后一帧 move 可能还没到手指抬起处，
   // 只认 move 位置会选错项（实测 move 停在分界前、松手越过分界仍选了前一项）
   if(commit&&wasDragging&&e&&typeof e.clientX==='number'){
    var r=bar.getBoundingClientRect(),cs=centers();
    var upX=Math.max(cs[0],Math.min(cs[cs.length-1],e.clientX-r.left+bar.scrollLeft));
    target=nearest(upX).item;
   }
   drag=null;
   if(dragRaf){cancelAnimationFrame(dragRaf);dragRaf=0;}
   flow.classList.remove('llb-flow-on');
   bar.classList.remove('llb-dragging');
   if(!wasDragging)return;
   if(!silent)suppressClickUntil=Date.now()+600;
   if(!commit){
    // 系统手势/取消：吸附回拖动前的选中项，不跳转；页面隐藏/返回恢复的静默取消不放特效
    if(startActive)activate(startActive,true,!silent);
    return;
   }
   target=target||startActive;
   if(!target)return;
   if(preview){activate(target,true,true);return;}
   // 滑回拖动前选中项且就在该页：只吸附不跳转（不回顶部，保留阅读位置）；
   // 但选中项只是别名归属（如帖子页选中版块）时，滑回它应和轻点一样跳到该项页面
   if(target===startActive&&isCurrentItem(target)){activate(target,true,true);return;}
   // 滑到外链/锚点/mailto/tel 项：照常打开，滑块滑回当前页项，不停在非页面项上
   if(!isPageItem(target)){target.click();matchActive();return;}
   // 先吸附动画再触发该项 click：无刷新/整页/pending 锁/当前页判定全走既有口径
   activate(target,true,true);
   target.click();
  }
  bar.addEventListener('pointerdown',function(e){
   if(drag||e.isPrimary===false)return;
   if(e.pointerType==='mouse'&&e.button!==0)return;
   if(!preview&&pendingHref)return;
   if(!e.target.closest||!e.target.closest('.llb-item'))return;
   drag={id:e.pointerId,startX:e.clientX,startY:e.clientY,lastClientX:e.clientX,
    active:false,startActive:bar.querySelector('.llb-item.llb-active'),target:null,
    targetX:0,currentX:0};
  });
  bar.addEventListener('pointermove',function(e){
   if(!drag||e.pointerId!==drag.id)return;
   var dx=e.clientX-drag.startX,dy=e.clientY-drag.startY;
   if(!drag.active){
    if(Math.abs(dy)>Math.abs(dx)&&Math.abs(dy)>10){drag=null;return;}
    if(Math.abs(dx)<8)return;
    drag.active=true;
    bar.classList.add('llb-dragging');
    try{bar.setPointerCapture(e.pointerId);}catch(err){}
    // 滑块从当前选中项出发滑向手指，不瞬间跳到按下处
    var cs0=centers();
    drag.currentX=drag.startActive?drag.startActive.offsetLeft+drag.startActive.offsetWidth/2:cs0[0];
   }
   e.preventDefault();
   drag.lastClientX=e.clientX;
   var r=bar.getBoundingClientRect();
   var cs=centers();
   drag.targetX=Math.max(cs[0],Math.min(cs[cs.length-1],e.clientX-r.left+bar.scrollLeft));
   drag.target=nearest(drag.targetX).item;
   queueDragFrame();
  });
  bar.addEventListener('pointerup',function(e){
   if(drag&&e.pointerId===drag.id)endDrag(true,e);
  });
  bar.addEventListener('pointercancel',function(e){
   if(drag&&e.pointerId===drag.id)endDrag(false);
  });
  // 拖动中切后台/跳走再返回（bfcache 恢复）：pointerup/cancel 可能永远不来，
  // 不取消的话拖动态卡死（滑块停在拉伸位、之后再也拖不动，实测返回后 dragging 残留）
  window.addEventListener('pagehide',function(){if(drag)endDrag(false,null,true);});
  document.addEventListener('visibilitychange',function(){if(document.hidden&&drag)endDrag(false,null,true);});
  bar.addEventListener('dragstart',function(e){e.preventDefault();});
  bar.addEventListener('contextmenu',function(e){if(drag&&drag.active)e.preventDefault();});
 })();
 matchActive();
 requestAnimationFrame(function(){var a=bar.querySelector('.llb-item.llb-active');if(a)movePill(a,false);});
 if(document.fonts&&document.fonts.ready)document.fonts.ready.then(function(){var a=bar.querySelector('.llb-item.llb-active');if(a)movePill(a,false);});
 var resizeTimer=null;
 window.addEventListener('resize',function(){clearTimeout(resizeTimer);resizeTimer=setTimeout(function(){var a=bar.querySelector('.llb-item.llb-active');if(a)movePill(a,false);},80);});
 if(!preview){
  // 消息/通知项可能不止一个，角标全部同步轮询（只更新第一个的话其余角标会停在旧数）
  var badges=Array.prototype.slice.call(bar.querySelectorAll('[data-llb-badge]'));
  function pollUnread(){
   if(!badges.length||document.hidden)return;
   var url=(window.bbs_notify_urls&&window.bbs_notify_urls.unread_count)||'';
   if(!url)return;
   fetch(url,{credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}})
   .then(function(r){return r.json();}).then(function(j){
    // 核心未读数接口返回 {code:0,data:{total:N}}，只认 unread_count 会恒为 NaN、角标永远不更新
    var raw=j&&(j.unread_count!==undefined?j.unread_count:(j.data&&(j.data.unread_count!==undefined?j.data.unread_count:j.data.total)));
    var n=parseInt(raw,10);
    if(isNaN(n))return;
    badges.forEach(function(badge){
     badge.textContent=n>99?'99+':String(n);
     badge.hidden=n<=0;
    });
   }).catch(function(){});
  }
  function fromBar(e){
   var t=e.target;
   return t&&t.closest&&t.closest('[data-llb-bar]')===bar;
  }
  // 响应不含 #body（message 跳转片段/异常页）时阻止 swap 掏空页面，回退整页跳转由服务端处理重定向
  document.addEventListener('htmx:before:swap',function(e){
   if(!fromBar(e))return;
   var text=(e.detail&&e.detail.ctx&&e.detail.ctx.text)||'';
   if(text&&text.indexOf('id="body"')===-1&&text.indexOf("id='body'")===-1){
    e.preventDefault();
    fallback(pendingHref);
   }
  });
  document.addEventListener('htmx:after:swap',function(e){
   var mine=fromBar(e);
   if(mine){
    fellBack=false;
    clearPending();
    window.scrollTo(0,0);
   }else if(pendingHref){
    // 已通过站内其他链接换页：取消底栏在途锁与超时回退，防 12 秒后被旧目标整页跳转劫持
    clearPending();
   }
   matchActive();
   pollUnread();
  });
  // 网络层失败：回退普通整页跳转
  document.addEventListener('htmx:error',function(e){
   if(fromBar(e))fallback(pendingHref);
  });
  document.addEventListener('htmx:finally:request',function(e){
   if(fromBar(e)&&!fellBack)clearPending();
  });
  window.addEventListener('popstate',function(){clearPending();setTimeout(matchActive,0);});
  // bfcache 返回：走时在途的无刷新请求已作废，不清 pending 的话底栏点击被锁、旧目标超时回退还会劫持跳转
  window.addEventListener('pageshow',function(e){
   if(!e.persisted)return;
   clearPending();fellBack=false;matchActive();pollUnread();
  });
  document.addEventListener('htmx:after:history:update',function(){setTimeout(matchActive,0);});
  if(badges.length){setInterval(pollUnread,30000);document.addEventListener('visibilitychange',pollUnread);}
 }
}
Array.prototype.forEach.call(document.querySelectorAll('[data-llb-bar]'),initBar);
})();
