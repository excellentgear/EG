<?php
/**
 * 製程流程 → PFMEA ／ 管制計畫 的切換列（三頁共用）。
 * include 前設 $APQP_CUR = 'flow' | 'pfmea' | 'cp'。
 * 頁面若定義 window.apqpContext() 回 {part:'料號', editing:bool}：
 * 切換時帶料號過去；編輯中一律開新分頁，避免未存的內容不見。
 */
$apqpItems = [
    'flow'  => ['製程流程設定', '../QA/process_flow.php', 'fa-sitemap'],
    'pfmea' => ['PFMEA', '../TD/pfmea.php', 'fa-warning'],
    'cp'    => ['管制計畫 CP', '../QA/control_plan.php', 'fa-check-square-o'],
];
?>
<style>
    .apqp-sw { display:flex; align-items:center; gap:6px; flex-wrap:wrap; clear:both; margin:2px 0 8px; font-size:13px; }
    .apqp-sw a { display:inline-block; padding:4px 14px; border:1px solid #d8c3a0; border-radius:15px; background:#FDF6EC; color:#8A5A2B; text-decoration:none; line-height:20px; }
    .apqp-sw a:hover { background:#F7E0BD; color:#6b4a28; }
    .apqp-sw a.on { background:#F0A24B; border-color:#d98a33; color:#fff; font-weight:bold; }
    .apqp-sw .ar { color:#B5762A; }
    @media print { .apqp-sw { display:none !important; } }
</style>
<div class="apqp-sw">
<?php foreach ($apqpItems as $k => $it): ?>
<?php   if ($k === 'pfmea'): ?><span class="ar"><i class="fa fa-long-arrow-right"></i></span><?php endif; ?>
<?php   if ($k === 'cp'): ?><span class="ar">／</span><?php endif; ?>
    <a href="<?= $it[1] ?>" data-apqp="<?= $k ?>" class="<?= ($APQP_CUR ?? '') === $k ? 'on' : '' ?>"><i class="fa <?= $it[2] ?>"></i> <?= $it[0] ?></a>
<?php endforeach; ?>
</div>
<?php if (!defined('APQP_SWITCH_JS')): define('APQP_SWITCH_JS', 1); ?>
<script>
document.addEventListener('click', function (e) {
    var a = e.target.closest ? e.target.closest('a[data-apqp]') : null;
    if (!a) return;
    if (a.classList.contains('on')) { e.preventDefault(); return; }
    var c = window.apqpContext ? window.apqpContext() : {};
    var base = a.getAttribute('href').split('?')[0];
    var url = base + (c && c.part ? '?kw=' + encodeURIComponent(c.part) : '');
    if (c && c.editing) { e.preventDefault(); window.open(url, '_blank'); }
    else { a.setAttribute('href', url); }
});
</script>
<?php endif; ?>
