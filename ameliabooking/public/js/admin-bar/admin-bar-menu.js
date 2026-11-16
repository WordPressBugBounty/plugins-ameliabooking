(function () {
    'use strict';

    var BOOKING_LINKS = '#wp-admin-bar-amelia-add-appointment a, ' +
        '#wp-admin-bar-amelia-add-package a, ' +
        '#wp-admin-bar-amelia-add-event a';

    // Close admin bar menu when clicking booking submenu items
    document.addEventListener('click', function (e) {
        var target = e.target;

        if (!target || typeof target.closest !== 'function') {
            return;
        }

        var link = target.closest(BOOKING_LINKS);

        if (!link) {
            return;
        }

        // Close the admin bar menu
        var menus = document.querySelectorAll('#wpadminbar li.menupop');

        for (var i = 0; i < menus.length; i++) {
            menus[i].classList.remove('hover');
        }

        // If we're already on the bookings page, just update the hash
        var currentPage = window.location.href.split('#')[0];
        var targetPage = link.href.split('#')[0];

        if (currentPage === targetPage) {
            e.preventDefault();
            var hash = link.href.split('#')[1];
            if (hash) {
                window.location.hash = hash;
            }
        }
    });

})();
