
(function () {
    function initCampaigns() {
        var campaigns = document.querySelectorAll('.client-ad-campaign');
        if (!campaigns.length) {
            return;
        }

        campaigns.forEach(function (container) {
            if (container.classList.contains('client-ad-campaign-carousel')) {
                var swiperEl = container.querySelector('.cap-swiper-container');
                if (swiperEl) {
                    new Swiper(swiperEl, {
                        loop: true,
                        pagination: {
                            el: swiperEl.querySelector('.swiper-pagination'),
                            clickable: true
                        },
                        navigation: {
                            nextEl: swiperEl.querySelector('.swiper-button-next'),
                            prevEl: swiperEl.querySelector('.swiper-button-prev')
                        }
                    });
                }
            }

            var link = container.querySelector('.cap-campaign-link');
            if (link) {
                link.addEventListener('click', function () {
                    trackClick(container);
                });
            }
        });
    }

    function trackClick(container) {
        if (!window.ClientAdminPortal || !window.ClientAdminPortal.ajaxUrl) {
            return;
        }

        var campaignId = container.getAttribute('data-campaign');
        var nonce = container.getAttribute('data-nonce');
        if (!campaignId || !nonce) {
            return;
        }

        var payload = new FormData();
        payload.append('action', window.ClientAdminPortal.action);
        payload.append('campaign_id', campaignId);
        payload.append('nonce', nonce);

        if (navigator.sendBeacon) {
            var params = new URLSearchParams();
            params.append('action', window.ClientAdminPortal.action);
            params.append('campaign_id', campaignId);
            params.append('nonce', nonce);
            navigator.sendBeacon(window.ClientAdminPortal.ajaxUrl, params);
        } else {
            fetch(window.ClientAdminPortal.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                body: payload
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initCampaigns);
    } else {
        initCampaigns();
    }
})();
