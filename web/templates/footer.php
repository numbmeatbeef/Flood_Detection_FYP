<?php
declare(strict_types=1);
$needs = $GLOBALS['__page']['needs'] ?? [];
?>
</main>
</div>
<footer class="site-footer">
    <p>Flood Risk Prediction and Monitoring System, a final year project prototype. Water-level statuses follow the
        JPS thresholds: Normal, Alert (Waspada), Warning (Amaran) and Danger (Bahaya).</p>
</footer>
<?php if (in_array('chart', $needs, true)): ?>
<script src="<?= e(asset('vendor/chart.umd.js')) ?>"></script>
<?php endif; ?>
<?php if (in_array('map', $needs, true)): ?>
<script src="<?= e(asset('vendor/leaflet/leaflet.js')) ?>"></script>
<?php endif; ?>
<script src="<?= e(asset('js/app.js')) ?>"></script>
</body>
</html>
