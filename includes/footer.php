<?php require_once __DIR__ . '/functions.php'; ?>
</main>
<footer class="dashboard-footer" role="contentinfo">
  <div class="footer-logo-brand">
    <img src="<?= e(getDashboardLogoUrl()) ?>" alt="Mekdela Amba University Logo">
    <span class="footer-copyright"><?= e(getDashboardCopyrightText()) ?></span>
  </div>
  <small class="footer-developer-credit">Developed by: Getaneh Markie Yeshanew | Department of Computer Science</small>
</footer>
</div>
<script src="../assets/js/admin.js?v=<?= (int) (@filemtime(__DIR__ . '/../assets/js/admin.js') ?: 0) ?>"></script>
<script src="/mau_sdss/js/dashboard-content.js"></script>
</body>

</html>