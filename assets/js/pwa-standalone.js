(function () {
  /**
   * Mark installed-app chrome only. Do not bounce the public Home page to login.
   * PWA cold-start already uses manifest start_url (login.php). Broader display
   * modes used to false-positive and redirected normal browsers away from Home.
   */
  function isStandaloneApp() {
    try {
      if (window.navigator.standalone === true) {
        return true;
      }
    } catch (e) {}
    try {
      return window.matchMedia('(display-mode: standalone)').matches;
    } catch (e2) {
      return false;
    }
  }
  if (!isStandaloneApp()) {
    return;
  }
  document.documentElement.classList.add('is-pwa');
})();
