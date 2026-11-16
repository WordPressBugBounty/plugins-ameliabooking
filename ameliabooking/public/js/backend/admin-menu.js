(function () {
    'use strict';

    function init() {
        if (!window.wpAmeliaAdminMenu || !window.wpAmeliaAdminMenu.openInNewTab) {
            return;
        }

        var upgradeLinks = document.querySelectorAll('a[href="admin.php?page=wpamelia-upgrade"]');

        for (var i = 0; i < upgradeLinks.length; i++) {
            upgradeLinks[i].setAttribute('target', '_blank');
            upgradeLinks[i].setAttribute('rel', 'noopener noreferrer');
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

})();
