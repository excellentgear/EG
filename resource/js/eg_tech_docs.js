/* 技術文件前端（2026-12-23 由 views/Sales/Tech_Docs.php 內嵌 script 拆出，行為不變）。設定由頁面提供 window.TD_CFG={csrf,isAdmin,api} */
(function(){
  var CSRF = window.TD_CFG.csrf, API = window.TD_CFG.api;
  var IS_ADMIN = !!window.TD_CFG.isAdmin;
  var st = {exp:{}, grp:null, dirFiles:[], openMode:'window', privTags:[], myTags:[], mySel:[], myId:0, cat:'', tag:'', page:1, editId:0, allCats:[], allTags:[], tags:{}, selCats:[], vis:'public'};
  function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];}); }
  function post(d, cb, fd){
    if (fd) fd.append('csrf', CSRF); else d.csrf = CSRF;
    $.ajax({url:API, method:'POST', data: fd||d, processData: !fd, contentType: fd?false:'application/x-www-form-urlencoded; charset=UTF-8', dataType:'json'})
     .done(cb).fail(function(x){ alert('連線失敗（' + x.status + '）'); });
  }
  var tmr = null;
  var EXT_KIND = {pdf:'pdf',doc:'doc',docx:'doc',xls:'xls',xlsx:'xls',csv:'xls',jpg:'img',jpeg:'img',png:'img',gif:'img',tif:'img',tiff:'img'};
  var EXT_2D = ['dwg','idw'];
  var EXT_3D = ['stp','step','stl','obj','igs','iges','ipt','x_t'];
  function tagsHtml(d){
    var mt = d.my_tags || [];
    return (d.tags.length||mt.length) ? '<div>'+d.tags.map(function(x){return '<span class="td-tg" data-tag="'+esc(x)+'">#'+esc(x)+'</span>';}).join('')+mt.map(function(x){return '<span class="td-tg my" data-tag="'+esc(x)+'" title="我自己加的標籤">#'+esc(x)+'</span>';}).join('')+'</div>' : '';
  }
  function listRow(d, child){
    var url = API+'?action=file&id='+d.id, grp = !!d.is_group, mc = d.my_cats || [], cats = d.cats || [];
    var badge, ttl;
    if (grp) {
      var open = !!st.exp[d.id];
      badge = '<span class="td-ico dir" title="資料群組（點一下展開／收合）"><i class="fa fa-folder'+(open?'-open':'')+'"></i></span>';
      ttl = '<b>'+(open?'▾ ':'▸ ')+esc(d.title)+'</b> <span class="td-lbl">（'+d.items.length+' 個檔案）</span>';
    } else {
      badge = '<a class="td-ico '+(EXT_KIND[d.ext]||(EXT_3D.indexOf(d.ext)>=0?'d3':(d.ext==='dwg'?'cad':'')))+'" href="'+url+'" target="_blank" title="開啟">'+esc((d.ext||'FILE').toUpperCase().slice(0,4))+'</a>';
      ttl = '<b>'+esc(d.title)+'</b>';
    }
    return '<tr class="td-row'+(grp?' td-grp':'')+(child?' td-child':'')+'" data-id="'+d.id+'" data-url="'+url+'" data-ext="'+esc(d.ext||'')+'" data-ttl="'+esc(d.title)+'"><td data-l="名稱">'+badge+'<div class="td-ttl">'+ttl+tagsHtml(d)+'</div></td>'
      + '<td data-l="大類">'+(child?'':((cats.length||mc.length)?cats.map(esc).concat(mc.map(function(x){return '<span class="td-my-c" title="我自己的分類">'+esc(x)+'</span>';})).join('、'):'—'))+'</td>'
      + '<td data-l="可見度" class="c-vis">'+(d.visibility==='private'?'<span class="vis private">私人</span>':'')+'</td>'
      + '<td data-l="上傳者／時間">'+esc(d.uploader)+'<div class="td-lbl">'+esc(d.uploaded_at)+'</div></td>'
      + '<td data-l="操作" class="td-act">'
      + (EXT_2D.indexOf(d.ext)>=0 ? '<a href="#" class="td-dlo" data-id="'+d.id+'" title="下載原檔（DWG／IDW 原格式），用電腦上的 CAD 程式開啟">下載</a> ' : '')
      + (!d.mine && !child ? '<a href="#" class="td-mine" data-id="'+d.id+'" title="用我自己的大類與標籤整理這份文件（只有我看得到）">我的分類</a> ' : '')
      + (d.can_edit ? '<a href="#" class="td-edit" data-id="'+d.id+'">編輯</a> <a href="#" class="td-del dng" data-id="'+d.id+'">刪除</a>' : '') + '</td></tr>';
  }
  function catLabel(c){ return c==='__none' ? '（未分類）' : c; }
  function load(cb){
    post({action:'list', kw:$('#tdKw').val(), cat:st.cat, tag:st.tag, scope:$('#tdScope').val(), page:st.page, per:$('#tdPer').val()}, function(r){
      if (!r.success) { $('#tdBody').html('<tr><td colspan="5">'+esc(r.message)+'</td></tr>'); return; }
      st.allCats = r.all_cats; st.tags = r.tags; st.allTags = r.all_tags; st.privTags = r.priv_tags || []; st.myTags = r.my_tags || []; setOpenMode(r.open_mode, true);
      var h = '<span class="td-lbl">大類：</span><span class="td-chip'+(st.cat===''?' on':'')+'" data-cat="">全部</span>';
      r.cats.forEach(function(c){ h += '<span class="td-chip'+(st.cat===c.c?' on':'')+'" data-cat="'+esc(c.c)+'">'+esc(catLabel(c.c))+(c.p?'<i class="td-pv" title="私人大類">私</i>':'')+' '+c.n+(st.cat===c.c?'<b class="td-plus" title="把文件加入這個大類（文件可同時屬於多個大類）">＋</b>':'')+'</span>'; });
      $('#tdCats').html(h);
      var t = '<span class="td-lbl">#標籤：</span>';
      Object.keys(r.tags).forEach(function(k){ t += '<span class="td-tg'+(st.tag===k?' on':'')+'" data-tag="'+esc(k)+'">#'+esc(k)+' <span style="color:#a08a6f">'+r.tags[k]+'</span></span>'; });
      if (Object.keys(r.tags).length===0) t += '<span class="td-lbl">（無）</span>';
      $('#tdTags').html(t);
      var rows = '';
      r.rows.forEach(function(d){
        st['row'+d.id] = d; rows += listRow(d, false);
        if (d.is_group && st.exp[d.id]) d.items.forEach(function(c){ st['row'+c.id] = c; rows += listRow(c, true); });
      });
      $('table.td-tbl').toggleClass('no-vis', !r.rows.some(function(d){ return d.visibility==='private'; }));
      $('#tdBody').html(rows || '<tr><td colspan="5">沒有符合的文件</td></tr>');
      var per = parseInt($('#tdPer').val(),10), pages = Math.max(1, Math.ceil(r.total/per));
      $('#tdInfo').text('共 '+r.total+' 筆，第 '+st.page+' / '+pages+' 頁');
      $('#tdPrev').prop('disabled', st.page<=1); $('#tdNext').prop('disabled', st.page>=pages);
      if (cb) cb();
    });
  }
  $('#tdKw').on('input', function(){ clearTimeout(tmr); tmr = setTimeout(function(){ st.page=1; load(); }, 250); });
  $('#tdScope,#tdPer').on('change', function(){ st.page=1; load(); });
  $('#tdPrev').on('click', function(){ st.page--; load(); });
  $('#tdNext').on('click', function(){ st.page++; load(); });
  $('#tdCats').on('click','.td-chip', function(e){ if ($(e.target).hasClass('td-plus')) { openPick(); return; } st.cat = $(this).attr('data-cat'); st.page=1; load(); });
  $('body').on('click','#tdTags .td-tg, #tdBody .td-tg', function(){ var t=$(this).attr('data-tag'); st.tag = (st.tag===t?'':t); st.page=1; load(); });

  /* ── 上傳／編輯視窗 ── */
  st.rows = [];
  function readRows(){ $('#tdNames .td-fr').each(function(i){ if (st.rows[i]) { st.rows[i].name=$(this).find('.td-nm-in').val(); st.rows[i].tags=$(this).find('.td-nm-tag').val(); } }); }
  function catChips(i){
    return st.allCats.length ? st.allCats.map(function(c){
      return '<span class="td-chip'+(st.rows[i].cats.indexOf(c.n)>=0?' on':'')+'" data-i="'+i+'" data-c="'+esc(c.n)+'">'+esc(c.n)+(c.p?'<i class="td-pv" title="私人大類">私</i>':'')+'</span>';
    }).join('') : '<span class="td-lbl">尚無大類，請先「管理大類」新增</span>';
  }
  function lkBtn(i,k,locked){ return '<button type="button" class="td-lk'+(locked?'':' open')+'" data-i="'+i+'" data-k="'+k+'" title="'+(locked?'已鎖定（避免誤改）：點一下解鎖才能修改':'修改中：點一下重新鎖定')+'"><i class="fa fa-'+(locked?'lock':'pencil')+'"></i></button>'; }
  function rowHtml(i){
    var r = st.rows[i], edit = (r.lockName !== undefined);
    return '<div class="td-fr" data-i="'+i+'"><div class="td-nm"><span>'+(i+1)+'.</span><input type="text" class="form-control input-sm td-nm-in" maxlength="200" placeholder="名稱" value="'+esc(r.name)+'" title="'+esc(r.hint||r.name)+'"'+(r.lockName?' readonly style="background:#f3ece0"':'')+'>'
      + (edit ? lkBtn(i,'Name',r.lockName) : '')
      + '<input type="text" class="form-control input-sm td-nm-tag" placeholder="標籤，例：鍵槽 熱處理" autocomplete="off" value="'+esc(r.tags)+'" style="flex:0 0 26%">'
      + (r.noCat ? '' : '<button type="button" class="td-cbtn'+(r.cats.length?' has':'')+'" data-i="'+i+'" title="設定大類">大類'+(r.cats.length?'（'+r.cats.length+'）':'')+' ▾</button>')
      + (r.noCat ? '' : '<button type="button" class="td-vbtn'+(r.vis==='private'?' pv':'')+'" data-i="'+i+'" title="點一下切換共用／私人">'+(r.vis==='private'?'私人':'共用')+'</button>') + '</div>'
      + (r.noCat ? '' : '<div class="td-fcat" data-i="'+i+'" style="display:'+(r.open?'flex':'none')+'">'+catChips(i)+'</div>') + '</div>';
  }
  function renderRows(){
    readRows();
    $('#tdNames').html(st.rows.map(function(r,i){ return rowHtml(i); }).join(''));
    $('#tdRowsLbl').toggle(st.rows.length>0);
    renderBulk();
  }
  function renderBulk(){
    var multi = st.rows.length>1 && !st.grp; $('#tdBulk').toggle(multi); if (!multi) return;
    $('#tdCatPick').html(st.allCats.length ? st.allCats.map(function(c){
      var all = st.rows.every(function(r){ return r.cats.indexOf(c.n)>=0; });
      return '<span class="td-chip'+(all?' on':'')+'" data-c="'+esc(c.n)+'">'+esc(c.n)+(c.p?'<i class="td-pv" title="私人大類">私</i>':'')+'</span>';
    }).join('') : '<span class="td-lbl">尚無大類，請先「管理大類」新增</span>');
    $('#tdVisBtns .td-chip').each(function(){ var v=$(this).attr('data-v'); $(this).toggleClass('on', st.rows.every(function(r){ return r.vis===v; })); });
  }
  $('#tdCatPick').on('click','.td-chip', function(){
    var c=$(this).attr('data-c'), all=st.rows.every(function(r){ return r.cats.indexOf(c)>=0; });
    st.rows.forEach(function(r){ var k=r.cats.indexOf(c); if (all) { if (k>=0) r.cats.splice(k,1); } else if (k<0) r.cats.push(c); });
    renderRows();
  });
  $('#tdVisBtns').on('click','.td-chip', function(){ var v=$(this).attr('data-v'); st.rows.forEach(function(r){ r.vis=v; }); renderRows(); });
  $('#tdNames').on('click','.td-lk', function(){ readRows(); var r=st.rows[+$(this).attr('data-i')], k='lock'+$(this).attr('data-k'); r[k] = !r[k]; renderRows(); });
  $('#tdNames').on('click','.td-vbtn', function(){ readRows(); var r=st.rows[+$(this).attr('data-i')]; r.vis = r.vis==='private' ? 'public' : 'private'; renderRows(); });
  $('#tdNames').on('click','.td-cbtn', function(){ readRows(); var r=st.rows[+$(this).attr('data-i')]; r.open=!r.open; renderRows(); });
  $('#tdNames').on('click','.td-fcat .td-chip', function(){ readRows(); var r=st.rows[+$(this).attr('data-i')], c=$(this).attr('data-c'), k=r.cats.indexOf(c); if (k>=0) r.cats.splice(k,1); else r.cats.push(c); renderRows(); });
  // 標籤聯想：針對目前游標所在的那一列標籤欄；列出已存在、包含輸入片段的標籤，沒輸入時列最常用的
  function tagTokens(v){ return v.replace(/[#,，、]/g,' ').split(/\s+/).filter(Boolean); }
  function renderTagSug(inp){
    st.focusIn = inp || null;
    if (!inp) { $('#tdTagSug').html(''); return; }
    var $box = $(inp).closest('.td-box').find('.td-sugbox'), isMy = $(inp).hasClass('td-my-tag');
    var v = inp.value, toks = tagTokens(v), endsSpace = /[\s,，、]$/.test(v);
    var cur = (!endsSpace && toks.length) ? toks[toks.length-1] : '';
    var have = toks.slice(0, endsSpace ? toks.length : Math.max(0,toks.length-1));
    var pool = isMy ? st.allTags.concat(st.myTags) : (st.vis==='private' ? st.allTags.concat(st.privTags, st.myTags) : st.allTags.concat(st.myTags));
    pool = pool.filter(function(t,i){ return pool.indexOf(t)===i; });   // 私人文件的標籤只在「私人」時才提示
    var list = pool.filter(function(t){ return have.indexOf(t)<0 && (cur==='' || t.toLowerCase().indexOf(cur.toLowerCase())>=0) && t!==cur; }).slice(0, 14);
    $box.html(list.length ? '<span class="td-lbl">'+(cur?'相似標籤：':'常用標籤：')+'</span>'+list.map(function(t){return '<span class="td-tg" data-t="'+esc(t)+'">#'+esc(t)+'</span>';}).join('') : '');
  }
  $('#tdNames').on('input focus', '.td-nm-tag', function(){ var r=st.rows[+$(this).closest('.td-fr').attr('data-i')]; st.vis = r ? r.vis : 'public'; renderTagSug(this); });
  $('#tdMyTag').on('input focus', function(){ renderTagSug(this); });
  $('.td-sugbox').on('mousedown', function(e){ e.preventDefault(); });   // 點建議時不要讓輸入欄失焦
  $('.td-sugbox').on('click','.td-tg', function(){
    var inp = st.focusIn; if (!inp) return;
    var v=inp.value, t=$(this).attr('data-t'), endsSpace=/[\s,，、]$/.test(v), toks=tagTokens(v);
    if (!endsSpace && toks.length) toks.pop();
    toks.push(t); inp.value = toks.join(' ')+' '; inp.focus(); renderTagSug(inp);
  });
  $('#tdFile').on('change', function(){
    var fs=this.files; st.rows=[];
    for (var i=0;i<fs.length;i++) st.rows.push({name:fs[i].name.replace(/\.[^.\/\\]+$/,''), tags:'', cats:[], vis:'public', open:false, hint:fs[i].name});
    renderRows(); renderTagSug(null);
  });
  function openM(d){
    st.editId = d ? d.id : 0; st.grp = null; $('#tdGrp').hide();
    $('#tdMTitle').text(d ? '編輯技術文件' : '上傳技術文件');
    $('#tdFileWrap').toggle(!d); $('#tdFile').val(''); $('#tdSave').text('儲存').prop('disabled', false);
    st.rows = d ? [{name:d.title, tags:d.tags.join(' ')+(d.tags.length?' ':''), cats:d.cats.slice(), vis:d.visibility, open:false, hint:d.orig_name, lockName:true, noCat:(d.parent_id>0)}] : [];
    $('#tdErr').text(''); renderRows(); renderTagSug(null); $('#tdMask').show();
  }
  $('#tdAdd').on('click', function(){ openM(null); });
  $('#tdCancel').on('click', function(){ $('#tdMask').hide(); });
  // 點選資料列（名稱／圖示／空白處）＝另開新視窗開啟內容；標籤與操作按鈕不觸發
  $('#tdBody').on('click','tr.td-row', function(e){
    if ($(e.target).closest('a,.td-chip,.td-tg,button').length) return;
    openDoc($(this));
  });
  $('#tdBody').on('click','.td-ico', function(e){ e.preventDefault(); openDoc($(this).closest('tr')); });
  /* 開啟方式（依個人，存資料庫）：新視窗／跳窗（跳窗只支援 PDF 與圖片預覽，其他類型一律下載） */
  function setOpenMode(m, fromServer){
    st.openMode = (m==='modal') ? 'modal' : 'window';
    $('#tdOpenMode .td-chip').each(function(){ $(this).toggleClass('on', $(this).attr('data-m')===st.openMode); });
  }
  $('#tdOpenMode').on('click','.td-chip', function(){
    var m=$(this).attr('data-m'); if (m===st.openMode) return; setOpenMode(m); post({action:'pref_set', mode:m}, function(){});
  });
  // 「跳窗」＝獨立的瀏覽器彈出視窗（不是頁內遮罩）：大小與位置比照技術文件跳窗；沒有跳窗可比照時用螢幕中央
  function openDoc($tr){
    var id=$tr.attr('data-id'), ext=$tr.attr('data-ext')||'';
    if ($tr.hasClass('td-grp')) { st.exp[id] = !st.exp[id]; load(); return; }   // 資料群組：展開／收合
    if (EXT_3D.indexOf(ext)>=0) { openUrl('Tech_Docs_3d.php?id='+id); return; }   // 3D：用跟料號主檔相同的檢視器
    if (EXT_2D.indexOf(ext)>=0) { openUrl(API+'?action=preview_dwg&id='+id); return; }   // DWG／IDW：點開先看轉好的 PDF 預覽（原檔保留，要原檔用該列的「下載」）
    openUrl($tr.attr('data-url'));
  }
  function openUrl(url){
    if (st.openMode==='modal') {
      var w=860, h=Math.round(window.screen.availHeight*0.8), l=Math.round((window.screen.availWidth-w)/2), t=Math.round((window.screen.availHeight-h)/2);
      try {
        var T=window.top, bx=T.document.getElementById('techDocsBox');
        if (bx) { var r=bx.getBoundingClientRect(); w=Math.round(r.width); h=Math.round(r.height);
          l=Math.round((T.screenX||0)+r.left); t=Math.round((T.screenY||0)+(T.outerHeight-T.innerHeight)+r.top); }
      } catch(e) {}
      var win = window.open(url, 'tdViewWin', 'popup=yes,width='+w+',height='+h+',left='+l+',top='+t+',resizable=yes,scrollbars=yes');
      if (!win) window.open(url, '_blank');   // 被瀏覽器擋下彈出視窗時退回新分頁
    } else window.open(url, '_blank');
  }
  $('#tdBody').on('click','.td-dlo', function(e){ e.preventDefault(); e.stopPropagation();
    var a=document.createElement('a'); a.href=API+'?action=file&id='+$(this).attr('data-id')+'&dl=1'; a.download=''; document.body.appendChild(a); a.click(); a.remove(); });
  $('#tdBody').on('click','.td-edit', function(e){ e.preventDefault(); openM(st['row'+$(this).attr('data-id')]); });
  $('#tdBody').on('click','.td-del', function(e){ e.preventDefault();
    var d = st['row'+$(this).attr('data-id')];
    if (!confirm('確定刪除「'+d.title+'」？'+(d.is_group?'資料群組裡的 '+d.items.length+' 個檔案會一併移除，':'檔案會一併移除，')+'無法復原。')) return;
    post({action:'delete', id:d.id}, function(r){ if(!r.success) alert(r.message); load(); });
  });
  $('#tdSave').on('click', function(){
    $('#tdErr').text('');
    if (st.grp) { saveGroup(); return; }
    readRows();
    var rows = st.rows;
    if (st.editId) {
      var r0 = rows[0];
      if (!r0 || !r0.name.trim()) { $('#tdErr').text('名稱不可空白'); return; }
      post({action:'update', id:st.editId, title:r0.name.trim(), tags:r0.tags, category:r0.cats.join('|'), visibility:r0.vis},
        function(r){ if(!r.success){ $('#tdErr').text(r.message); return; } $('#tdMask').hide(); load(); });
    } else {
      var files = Array.prototype.slice.call($('#tdFile')[0].files);
      if (!files.length) { $('#tdErr').text('請先選擇要上傳的檔案'); return; }
      for (var k=0;k<files.length;k++) if (!rows[k] || !rows[k].name.trim()) { $('#tdErr').text('第 '+(k+1)+' 個檔案的名稱不可空白'); return; }
      var i = 0, fails = [];
      $('#tdSave').prop('disabled', true);
      (function next(){
        if (i >= files.length) {
          $('#tdSave').prop('disabled', false).text('儲存');
          if (fails.length) { $('#tdErr').text('有 '+fails.length+' 個檔案失敗：'+fails.join('；')); }
          else $('#tdMask').hide();
          load(); return;
        }
        var idx = i++, file = files[idx], rw = rows[idx];
        $('#tdSave').text('上傳中 '+i+' / '+files.length+'…');
        var fd = new FormData(); fd.append('action','upload'); fd.append('file', file); fd.append('title', rw.name.trim()); fd.append('tags', rw.tags);
        fd.append('category', rw.cats.join('|')); fd.append('visibility', rw.vis);
        post(null, function(r){ if(!r.success) fails.push(file.name+'（'+r.message+'）'); next(); }, fd);
      })();
    }
  });

  /* ── 把文件加入目前選取的大類（加入不是搬移，文件可同時屬於多個大類）── */
  st.pickSel = [];
  var pickTmr = null;
  function pickLoad(){
    post({action:'cat_candidates', cat:st.cat, kw:$('#tdPickKw').val()}, function(r){
      if (!r.success) { $('#tdPickList').html('<div class="td-lbl">'+esc(r.message)+'</div>'); return; }
      $('#tdPickList').html(r.rows.length ? r.rows.map(function(d){
        return '<label class="td-pk"><input type="checkbox" data-id="'+d.id+'"'+(st.pickSel.indexOf(d.id)>=0?' checked':'')+'> <span class="td-ext">'+esc((d.ext||'FILE').toUpperCase().slice(0,4))+'</span> <b>'+esc(d.title)+'</b>'+(d.private?' <span class="vis private">私人</span>':'')
          + '<div class="td-lbl">大類：'+(d.cats.length?d.cats.map(esc).join('、'):'（未分類）')+'</div>'
          + (d.tags.length?'<div>'+d.tags.map(function(x){return '<span class="td-tg">#'+esc(x)+'</span>';}).join('')+'</div>':'')+'</label>';
      }).join('') + (r.more?'<div class="td-lbl" style="padding:4px 0">只顯示前 '+r.rows.length+' 筆，請用上方搜尋縮小範圍</div>':'') : '<div class="td-lbl">沒有可加入的文件（都已在這個大類，或沒有符合的）</div>');
      $('#tdPickCnt').text(st.pickSel.length);
    });
  }
  function openPick(){
    st.pickSel = []; $('#tdPickKw').val(''); $('#tdPickErr').text(''); $('#tdPickTtl').text('加入文件到大類：'+catLabel(st.cat));
    $('#tdPick').show(); pickLoad();
  }
  $('#tdPickKw').on('input', function(){ clearTimeout(pickTmr); pickTmr = setTimeout(pickLoad, 250); });
  $('#tdPickList').on('change','input[type=checkbox]', function(){
    var id=+$(this).attr('data-id'), k=st.pickSel.indexOf(id);
    if (this.checked && k<0) st.pickSel.push(id); if (!this.checked && k>=0) st.pickSel.splice(k,1);
    $('#tdPickCnt').text(st.pickSel.length);
  });
  $('#tdPickCancel').on('click', function(){ $('#tdPick').hide(); });
  $('#tdPickOk').on('click', function(){
    if (!st.pickSel.length) { $('#tdPickErr').text('請先勾選要加入的文件'); return; }
    post({action:'cat_assign', cat:st.cat, ids:JSON.stringify(st.pickSel)}, function(r){
      if (!r.success) { $('#tdPickErr').text(r.message); return; } $('#tdPick').hide(); load(); });
  });

  /* ── 上傳資料夾＝建立資料群組（群組名稱預設為資料夾名稱；大類只設在群組，群組內檔案各自設標籤）── */
  function renderGrp(){
    var g = st.grp; if (!g) { $('#tdGrp').hide(); return; }
    $('#tdGrp').show();
    $('#tdGrpCats').html(st.allCats.length ? st.allCats.map(function(c){
      return '<span class="td-chip'+(g.cats.indexOf(c.n)>=0?' on':'')+'" data-c="'+esc(c.n)+'">'+esc(c.n)+(c.p?'<i class="td-pv" title="私人大類">私</i>':'')+'</span>';
    }).join('') : '<span class="td-lbl">尚無大類，請先「管理大類」新增</span>');
    $('#tdGrpVis .td-chip').each(function(){ $(this).toggleClass('on', $(this).attr('data-v')===g.vis); });
  }
  $('#tdGrpCats').on('click','.td-chip', function(){ var c=$(this).attr('data-c'), i=st.grp.cats.indexOf(c); if (i>=0) st.grp.cats.splice(i,1); else st.grp.cats.push(c); renderGrp(); });
  $('#tdGrpVis').on('click','.td-chip', function(){ st.grp.vis=$(this).attr('data-v'); renderGrp(); });
  $('#tdGrpName').on('input', function(){ if (st.grp) st.grp.name=$(this).val(); });
  $('#tdGrpTags').on('input focus', function(){ if (st.grp) { st.grp.tags=$(this).val(); st.vis=st.grp.vis; } renderTagSug(this); });
  $('#tdAddDir').on('click', function(){ $('#tdDirIn').val('').click(); });
  $('#tdDirIn').on('change', function(){
    var fs = Array.prototype.slice.call(this.files).filter(function(f){ return !/^(~\$|\.)/.test(f.name) && !/^(thumbs\.db|desktop\.ini)$/i.test(f.name); });
    if (!fs.length) { alert('這個資料夾裡沒有可上傳的檔案'); return; }
    var folder = (fs[0].webkitRelativePath || '').split('/')[0] || '資料群組';
    st.editId = 0; st.dirFiles = fs; st.grp = {name:folder, tags:'', cats:[], vis:'public'};
    $('#tdMTitle').text('上傳資料夾（建立資料群組）'); $('#tdFileWrap').hide(); $('#tdFile').val('');
    $('#tdGrpName').val(folder); $('#tdGrpTags').val(''); $('#tdSave').text('儲存').prop('disabled', false); $('#tdErr').text('');
    st.rows = fs.map(function(f){ return {name:f.name.replace(/\.[^.\/\\]+$/,''), tags:'', cats:[], vis:'public', open:false, hint:f.webkitRelativePath||f.name, noCat:true}; });
    renderRows(); renderGrp(); renderTagSug(null); $('#tdMask').show();
  });
  function saveGroup(){
    readRows();
    var g = st.grp, rows = st.rows, files = st.dirFiles;
    if (!g.name.trim()) { $('#tdErr').text('資料群組名稱不可空白'); return; }
    for (var k=0;k<files.length;k++) if (!rows[k] || !rows[k].name.trim()) { $('#tdErr').text('第 '+(k+1)+' 個檔案的名稱不可空白'); return; }
    $('#tdSave').prop('disabled', true).text('建立群組…');
    post({action:'group_create', title:g.name.trim(), tags:g.tags, category:g.cats.join('|'), visibility:g.vis}, function(r){
      if (!r.success) { $('#tdSave').prop('disabled', false).text('儲存'); $('#tdErr').text(r.message); return; }
      var gid = r.id, i = 0, fails = [];
      (function next(){
        if (i >= files.length) {
          $('#tdSave').prop('disabled', false).text('儲存');
          if (fails.length) $('#tdErr').text('有 '+fails.length+' 個檔案失敗：'+fails.join('；')); else { $('#tdMask').hide(); st.grp=null; }
          st.exp[gid] = true; load(); return;
        }
        var idx = i++, file = files[idx], rw = rows[idx];
        $('#tdSave').text('上傳中 '+i+' / '+files.length+'…');
        var fd = new FormData(); fd.append('action','upload'); fd.append('file', file); fd.append('title', rw.name.trim()); fd.append('tags', rw.tags); fd.append('group_id', gid);
        post(null, function(r2){ if(!r2.success) fails.push(file.name+'（'+r2.message+'）'); next(); }, fd);
      })();
    });
  }

  /* ── 我的分類（個人疊加，存資料庫）── */
  function renderMyCats(){
    $('#tdMyCatPick').html(st.allCats.length ? st.allCats.map(function(c){
      return '<span class="td-chip'+(st.mySel.indexOf(c.n)>=0?' on':'')+'" data-c="'+esc(c.n)+'">'+esc(c.n)+(c.p?'<i class="td-pv" title="私人大類">私</i>':'')+'</span>';
    }).join('') : '<span class="td-lbl">尚無大類，請先「管理大類」新增</span>');
  }
  $('#tdMyCatPick').on('click','.td-chip', function(){ var c=$(this).attr('data-c'), i=st.mySel.indexOf(c); if(i>=0) st.mySel.splice(i,1); else st.mySel.push(c); renderMyCats(); });
  $('#tdBody').on('click','.td-mine', function(e){ e.preventDefault();
    var d = st['row'+$(this).attr('data-id')]; st.myId = d.id; st.mySel = d.my_cats.slice();
    $('#tdMyTtl').text(d.title); $('#tdMyTag').val(d.my_tags.join(' ')+(d.my_tags.length?' ':'')); $('#tdMyErr').text(''); $('#tdMyTagSug').html('');
    renderMyCats(); $('#tdMy').show(); });
  $('#tdMyCancel').on('click', function(){ $('#tdMy').hide(); });
  $('#tdMySave').on('click', function(){
    post({action:'my_set', id:st.myId, category:st.mySel.join('|'), tags:$('#tdMyTag').val()}, function(r){
      if(!r.success){ $('#tdMyErr').text(r.message); return; } $('#tdMy').hide(); load(); });
  });

  /* ── 管理大類 ── */
  st.catUnlock = {};
  function renderCatMgr(){
    var h = st.allCats.map(function(c){
      var can = true, canDel = !!(c.p || IS_ADMIN), key = (c.p?'p:':'s:')+c.n, open = !!st.catUnlock[key];
      return '<div class="td-nm"><input type="text" class="form-control input-sm cm-in" data-old="'+esc(c.n)+'" data-scope="'+(c.p?'private':'public')+'" data-key="'+esc(key)+'" value="'+esc(c.n)+'" maxlength="60"'+((can&&open)?'':' readonly style="background:#f3ece0"')+'>'
        + '<span style="width:auto;flex:0 0 auto;color:'+(c.p?'#DD5138':'#a08a6f')+'">'+(c.p?'<i class="td-pv">私</i>':'共用')+'</span>'
        + (can ? '<button type="button" class="td-lk cm-lk'+(open?' open':'')+'" data-key="'+esc(key)+'" title="'+(open?'修改中：點一下重新鎖定':'已鎖定（避免誤改）：點一下解鎖才能改名／刪除')+'"><i class="fa fa-'+(open?'pencil':'lock')+'"></i></button>'
          + (open ? '<button class="td-btn ghost cm-ren" style="padding:3px 9px">改名</button>'+(c.p?'<button class="td-btn ghost cm-pub" style="padding:3px 9px" title="改成共用後所有人都看得到，且不能再改回私人">改為共用</button>':'')+(canDel?'<button class="td-btn danger cm-del" style="padding:3px 9px">刪除</button>':'') : '') : '') + '</div>';
    }).join('');
    $('#tdCatList').html(h || '<div class="td-lbl">尚無大類</div>');
  }
  $('#tdCatList').on('click','.cm-lk', function(){ var k=$(this).attr('data-key'); st.catUnlock[k] = !st.catUnlock[k]; renderCatMgr(); });
  function openCatMgr(){ st.catUnlock = {}; $('#tdCatErr').text(''); renderCatMgr(); $('#tdCatMask').show(); }
  $('#tdCatMgr,#tdCatMgrLink,.tdCatMgrOpen').on('click', function(e){ e.preventDefault(); openCatMgr(); });
  $('#tdCatClose').on('click', function(){ $('#tdCatMask').hide(); load(function(){ if ($('#tdMask').is(':visible')) renderRows(); if ($('#tdMy').is(':visible')) renderMyCats(); }); });
  function catDone(r){ if(!r.success){ $('#tdCatErr').text(r.message); return; } $('#tdCatErr').text(''); load(renderCatMgr); }
  $('#tdCatAdd').on('click', function(){ var n=$('#tdCatNew').val().trim(); if(!n){ $('#tdCatErr').text('請輸入大類名稱'); return; }
    post({action:'cat_add', name:n, visibility:st.catVis||'public'}, function(r){ if(r.success) $('#tdCatNew').val(''); catDone(r); }); });
  $('#tdCatVis').on('click','.td-chip', function(){ st.catVis=$(this).attr('data-v'); $('#tdCatVis .td-chip').each(function(){ $(this).toggleClass('on', $(this).attr('data-v')===st.catVis); }); });
  $('#tdCatNew').on('keydown', function(e){ if(e.key==='Enter'){ e.preventDefault(); $('#tdCatAdd').click(); } });
  $('#tdCatList').on('click','.cm-ren', function(){ var inp=$(this).siblings('.cm-in'); var nn=inp.val().trim();
    if (nn===inp.attr('data-old')) return; post({action:'cat_rename', name:inp.attr('data-old'), scope:inp.attr('data-scope'), new_name:nn}, catDone); });
  $('#tdCatList').on('click','.cm-pub', function(){ var inp=$(this).siblings('.cm-in'), o=inp.attr('data-old');
    if (!confirm('把私人大類「'+o+'」改成共用？\n改成共用後所有人都看得到這個大類，而且不能再改回私人。')) return;
    post({action:'cat_publish', name:o}, catDone); });
  $('#tdCatList').on('click','.cm-del', function(){ var inp=$(this).siblings('.cm-in'), o=inp.attr('data-old');
    if (!confirm('刪除大類「'+o+'」？已歸入此大類的文件會移除這個大類（文件本身不會刪除）。')) return;
    post({action:'cat_delete', name:o, scope:inp.attr('data-scope')}, catDone); });
  load();
})();
