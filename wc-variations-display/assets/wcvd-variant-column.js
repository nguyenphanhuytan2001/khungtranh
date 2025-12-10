(function($){
  'use strict';
  $(function(){

    // === BỔ SUNG: đọc ID biến thể từ fragment #v123 ===
    function getPreselectFromHash() {
      if (window.location && window.location.hash) {
        const h = window.location.hash.trim();
        if (/^#v\d+$/.test(h)) {
          const id = parseInt(h.slice(2), 10); // cắt "#v"
          return Number.isNaN(id) ? 0 : id;
        }
      }
      return 0;
    }
    // ==================================================

    // Config (constants)
    const MAX_DOM_ITEMS = 100; // Tối đa số biến thể giữ trong DOM (windowing)

    // Iterate for every column (supports multiple on same page)
    $('.wcvd-variant-column').each(function(){
      const $col = $(this);
      if (!$col.length) return;

      // Parse per-column config from data-wcvd (fallback to global wcvdVars)
      let colDataRaw = $col.attr('data-wcvd') || '';
      let colCfg = {};
      try{
        colCfg = colDataRaw ? JSON.parse(colDataRaw) : (window.wcvdVars || {});
      }catch(e){
        colCfg = (window.wcvdVars || {});
      }

      const BATCH_SIZE = parseInt((colCfg && colCfg.per_page) || 5, 10);
      const pid   = parseInt($col.data('product'),10) || parseInt(colCfg.pid || 0,10);
      const nonce = $col.data('nonce') || colCfg.nonce || '';
      const total = parseInt(colCfg.variant_count || 0, 10);

      // === SỬA Ở ĐÂY: ưu tiên hash #v123, fallback về preselect_id cũ ===
      let preselectId = getPreselectFromHash();
      if (!preselectId) {
        preselectId = parseInt(colCfg.preselect_id || 0, 10) || 0;
      }
      // ================================================================

      const $list = $col.find('.wcvd-variant-list');
      const $btn  = $col.find('.wcvd-loadmore');
      const $productEl = $col.closest('.product');
      const $form = $productEl.find('.variations_form').first();
      const $summary = $productEl.find('.summary.entry-summary').first();
      const $gal  = $productEl.find('.product-gallery, .woocommerce-product-gallery').first();

      let page=1, hasMore=true, isLoading=false, prefetchCache=null, renderSyncObs;
      let scrollSyncObs, lastUserClickAt=0;

      // --- Sticky Product Info ---
      function stickInfo(){
        const $info = $productEl.find('.product-info.summary, .summary.entry-summary').first();
        if ($info.length){
          if(!$info.hasClass('wcvd-sticky-inner')) $info.wrapInner('<div class="wcvd-sticky-inner"></div>');
          const adminBarH = $('#wpadminbar').outerHeight()||0;
          const headerH=$('.site-header, .header, .header-wrapper, header').filter(function(){
            return window.getComputedStyle(this).position=='fixed';
          }).first().outerHeight()||0;
          const top = 24+adminBarH+headerH;
          document.documentElement.style.setProperty('--wcvd-sticky-top',top+'px');
          $info.find('.wcvd-sticky-inner').css('top',top+'px');
          if($gal.length){
            const h = $gal.outerHeight() || 0;
            $info[0].style.setProperty('--wcvd-minh',h?(h+'px'):'auto');
          }
        }
      }

      // --- Skeleton loader ---
      function showSkeleton(count=BATCH_SIZE) {
        const s = Array.from({length:count},()=>`<div class="wcvd-skeleton" style="height:88px;margin-bottom:8px;background:#f3f3f3;border-radius:6px;animation:wcvd-pulse 1.2s infinite;"></div>`).join('');
        $list.append(`<div class="wcvd-skeleton-wrap" aria-hidden="true">${s}</div>`);
      }
      function hideSkeleton(){ $list.find('.wcvd-skeleton-wrap').remove(); }

      // --- Remove Items Out of Window ---
      function removeOldItems(){
        const $items = $list.find('.wcvd-variant-item');
        if ($items.length > MAX_DOM_ITEMS) {
          $items.slice(0, $items.length-MAX_DOM_ITEMS).remove();
        }
      }

      // --- AddToCart fastpath ---
      function fastEnableAddToCart(vid){
        if(!$form.length||!vid) return;
        $form.find('input[name="variation_id"]').val(vid);
        $form.find('.single_add_to_cart_button').prop('disabled',false).removeClass('disabled');
        $form.find('.single_variation_wrap').removeClass('woocommerce-variation-add-to-cart-disabled');
      }

      // --- Price sync ---
      let originalParentPriceHTML = '';
      if($summary.length){
        const $pp = $summary.find('.price').first();
        if($pp.length) originalParentPriceHTML = $pp.html();
      }
      function injectVarPriceHTML(priceHTML){
        if(!$summary.length) return;
        const $pp = $summary.find('.price').first();
        if(!$pp.length) return;
        $summary.addClass('wcvd-price-injected');
        $pp.html(priceHTML||originalParentPriceHTML||'');
      }
      $(document).on('found_variation', function(_e, variation){
        if(variation && variation.price_html!=null) injectVarPriceHTML(variation.price_html);
      });
      $(document).on('reset_data', injectVarPriceHTML.bind(null,''));

      // --- Attribute sync ---
      function applyAttrsToForm(attrs){
        if(!$form.length||!attrs) return;
        let changed=false;
        Object.entries(attrs).forEach(([k,v])=>{
          const key = k.startsWith('attribute_')?k:`attribute_${k}`;
          const $sel = $form.find(`select[name="${key}"]`);
          if($sel.length && ($sel.val()||'')!==(v||'')){ $sel.val(v); changed=true; }
        });
        if(changed) $form.find('select').trigger('change',{wcvdSilent:true});
      }
      function safeJSON(str){ try{ return JSON.parse(str||'{}'); }catch(e){ return {}; } }
      function activateItem($item, opts={}){
        if(!$item||!$item.length) return;
        const attrs = safeJSON($item.attr('data-variation-attrs'));
        const vid = parseInt($item.attr('data-variation-id'),10)||0;
        applyAttrsToForm(attrs); fastEnableAddToCart(vid);
        if(!opts.silentHighlight){
          $item.addClass('is-active').attr({'aria-pressed':'true','aria-current':'true'})
            .siblings('.wcvd-variant-item').removeClass('is-active').removeAttr('aria-current').attr('aria-pressed','false');
        }
      }

      // --- Scroll Sync with Windowed Observers ---
      function mountScrollSync(){
        if(scrollSyncObs){ scrollSyncObs.disconnect(); }
        scrollSyncObs = new IntersectionObserver((entries)=>{
          if(Date.now()-lastUserClickAt<700) return;
          const cand = entries.filter(e=>e.isIntersecting).map(e=>e.target);
          if(cand.length){
            let centerY = window.innerHeight/2;
            let best; let min=1e6;
            cand.forEach(el=>{
              const r=el.getBoundingClientRect(),cy=(r.top+r.bottom)/2,dist=Math.abs(cy-centerY);
              if(dist<min){min=dist;best=el;}
            });
            if(best) activateItem($(best),{silentHighlight:true});
          }
        },{threshold:0.53});
        $list.find('.wcvd-variant-item').slice(-MAX_DOM_ITEMS).each(function(){
          scrollSyncObs.observe(this);
        });
      }
      $(document).on('wcvd:variants_appended', function(e, $frag){
        mountScrollSync();
      });

      // --- Infinite load more via IO with windowing ---
      function mountLoadMoreObserver(){
        if(renderSyncObs) renderSyncObs.disconnect();
        if(!('IntersectionObserver' in window) || !hasMore) return;
        const items = $list.find('.wcvd-variant-item');
        if(!items.length) return;
        const trigger = items.get(Math.max(0,items.length-2));
        if(!trigger) return;
        renderSyncObs = new IntersectionObserver((ents)=>{
          if(ents.some(e=>e.isIntersecting)&&!isLoading&&hasMore){
            renderSyncObs.unobserve(trigger); loadBatch(page);
          }
        },{threshold:0.7});
        renderSyncObs.observe(trigger);
      }

      // Prefetch next batch (idle-friendly)
      function prefetchNext(){
        if(!hasMore||isLoading||prefetchCache) return;
        const ajaxUrl = colCfg.ajax || (window.wcvdVars && wcvdVars.ajax);
        if(!ajaxUrl) return;
        try {
          if ('requestIdleCallback' in window) {
            requestIdleCallback(()=>{
              fetch(ajaxUrl,{
                method:'POST',
                headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},
                body:new URLSearchParams({action:'wcvd_load_more',product_id:pid,page:page,nonce:nonce}).toString()
              }).then(r=>r.json()).then(res=>{if(res&&res.success)prefetchCache=res;});
            },{timeout:2000});
          } else {
            fetch(ajaxUrl,{
              method:'POST',
              headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},
              body:new URLSearchParams({action:'wcvd_load_more',product_id:pid,page:page,nonce:nonce}).toString()
            }).then(r=>r.json()).then(res=>{if(res&&res.success)prefetchCache=res;});
          }
        } catch(e){}
      }
      function schedulePrefetchNearEnd(){
        const items=$list.find('.wcvd-variant-item');
        if(!items.length||!('IntersectionObserver' in window)) return;
        const trigger=items.get(Math.max(0,items.length-3)),io=new IntersectionObserver((es)=>{
          if(es.some(e=>e.isIntersecting)){io.disconnect();prefetchNext();}
        },{threshold:0.12});
        if(trigger) io.observe(trigger);
      }

      // --- Popup mobile (per-column popup to avoid cross-product moves) ---
      const $popupOverlay = $('<div class="wcvd-popup-overlay" aria-hidden="true"></div>');
      const $popup = $(`
        <div class="wcvd-popup" role="dialog" aria-modal="true" aria-label="Product quick view">
          <div class="wcvd-popup-inner">
            <div class="wcvd-popup-media"></div>
            <div class="wcvd-popup-summary-host"></div>
            <button class="wcvd-popup-close" aria-label="Close">×</button>
          </div>
        </div>
      `);
      // append to body once per column (safe)
      $('body').append($popupOverlay,$popup);
      const $media   = $popup.find('.wcvd-popup-media');
      const $host    = $popup.find('.wcvd-popup-summary-host');
      const $summaryOriginal = $summary;
      let $summaryPlaceholder = null;
      let popupOpen=false,scrollYBeforeLock=0;
      function lockScroll(){scrollYBeforeLock=window.scrollY||window.pageYOffset||0;$('html,body').addClass('wcvd-no-scroll');document.body.style.position='fixed';document.body.style.top=`-${scrollYBeforeLock}px`;document.body.style.left='0';document.body.style.right='0';document.body.style.width='100%';}
      function unlockScroll(){$('html,body').removeClass('wcvd-no-scroll');document.body.style.position='';document.body.style.top='';document.body.style.left='';document.body.style.right='';document.body.style.width='';window.scrollTo(0,scrollYBeforeLock||0);}
      function openPopupMobile($item){
        if(!window.matchMedia('(max-width:1023px)').matches||popupOpen) return;
        const $img = $item.find('img').first();
        const src = $img.attr('data-large_image')||$img.attr('src')||'';
        $media.empty().append(src?`<img class="wcvd-popup-img" src="${src}" alt="" loading="lazy">`:'');

        if($summaryOriginal&&$summaryOriginal.length){
          if(!$summaryPlaceholder){
            $summaryPlaceholder=$('<div class="wcvd-summary-placeholder" aria-hidden="true"></div>');
            $summaryOriginal.after($summaryPlaceholder);
          }
          $host.append($summaryOriginal);
        }
        $popupOverlay.show().attr('aria-hidden','false');
        $popup.show(); lockScroll(); popupOpen=true;
      }
      function closePopup(){
        if(!popupOpen) return;
        if($summaryOriginal&&$summaryOriginal.length&&$summaryPlaceholder&&$summaryPlaceholder.length){
          $summaryPlaceholder.before($summaryOriginal); $summaryPlaceholder.remove(); $summaryPlaceholder=null;
        }
        $popupOverlay.hide().attr('aria-hidden','true'); $popup.hide(); unlockScroll(); popupOpen=false;
      }
      $popup.on('click','.wcvd-popup-close', closePopup);
      $popupOverlay.on('click',closePopup);

      // --- AJAX load more batch + windowing logic ---
      function loadBatch(p){
        if(isLoading||!hasMore) return;
        const ajaxUrl = colCfg.ajax || (window.wcvdVars && wcvdVars.ajax);
        if(!ajaxUrl) return;
        isLoading=true; showSkeleton();
        const done=(res)=>{
          if(res&&res.success){
            const html=(res.data&&res.data.html)||'';
            if($.trim(html)){
              const $frag=$(html); $list.append($frag);
              $(document).trigger('wcvd:variants_appended',[$frag]);
              stickInfo(); removeOldItems();
            }
            hasMore=!!(res.data&&res.data.has_more); page=(res.data&&res.data.next)||(p+1);
            if(!hasMore){ $btn.hide();if(renderSyncObs)renderSyncObs.disconnect(); }
            else{ prefetchCache=null; schedulePrefetchNearEnd(); }
          }
        };
        if(prefetchCache){
          const res = prefetchCache;
          prefetchCache = null; hideSkeleton(); isLoading=false;
          done(res);
          if(hasMore) mountLoadMoreObserver();
          return;
        }
        $.post(ajaxUrl,{
          action:'wcvd_load_more',product_id:pid,page:p,nonce:nonce
        }).done(res=>{ done(res); if(hasMore) mountLoadMoreObserver(); })
        .fail(()=>{ hasMore=false; $btn.hide(); if(renderSyncObs)renderSyncObs.disconnect(); })
        .always(()=>{ hideSkeleton(); isLoading=false; });
      }

      // --- Events ---
      $btn.on('click', function(){ if(isLoading||!hasMore) return; loadBatch(page); });
      $col.on('click', '.wcvd-variant-item', function(e){
        e.preventDefault(); lastUserClickAt=Date.now(); activateItem($(this)); mountScrollSync();
        if(window.matchMedia('(max-width:1023px)').matches)
          setTimeout(()=>openPopupMobile($(this)),0);
      });
      $col.on('click', '.wcvd-variant-img', function(e){
        if(window.matchMedia('(max-width:1023px)').matches){
          e.preventDefault(); openPopupMobile($(this).closest('.wcvd-variant-item'));
        }
      });

      // --- Init on load ---
      window.addEventListener('load', ()=>{
        stickInfo();
        if(preselectId){
          const $target = $list.find('.wcvd-variant-item[data-variation-id="'+preselectId+'"]').first();
          if($target.length) {
            activateItem($target);
          } else {
            // Nếu biến thể nằm ở batch sau, lần batch đầu vẫn active item đầu tiên.
            requestAnimationFrame(()=>activateItem($list.find('.wcvd-variant-item').first()));
          }
        } else {
          requestAnimationFrame(()=>activateItem($list.find('.wcvd-variant-item').first()));
        }
        schedulePrefetchNearEnd(); mountLoadMoreObserver(); mountScrollSync();
      });
      $(window).on('resize',stickInfo);
      if(window.wcvdDebug){console.log('WCVD Column ready', pid, {total,BATCH_SIZE: BATCH_SIZE,MAX_DOM_ITEMS,preselectId});}
    });
  });
})(jQuery);