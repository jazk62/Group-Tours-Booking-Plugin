/* Age Tours — Modal + Load More + Booking Form */
(function () {
    'use strict';

    /* ══════════════════════════════════════════
       MODAL
    ══════════════════════════════════════════ */
    var overlay = document.createElement('div');
    overlay.className = 'gt-modal-overlay';
    overlay.innerHTML =
        '<div class="gt-modal-wrap" id="gt-modal-wrap">' +
            '<button class="gt-modal-close" id="gt-modal-close" aria-label="Close">&#x2715;</button>' +
            '<div id="gt-modal-body"></div>' +
        '</div>';
    document.body.appendChild(overlay);

    var wrap  = document.getElementById('gt-modal-wrap');
    var body  = document.getElementById('gt-modal-body');
    var close = document.getElementById('gt-modal-close');

    function openModal() {
        overlay.classList.add('is-open');
        document.body.style.overflow = 'hidden';
        wrap.scrollTop = 0;
    }

    function closeModal() {
        overlay.classList.remove('is-open');
        document.body.style.overflow = '';
        setTimeout(function () { body.innerHTML = ''; }, 350);
    }

    close.addEventListener('click', closeModal);
    overlay.addEventListener('click', function (e) { if (e.target === overlay) closeModal(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(); });

    /* ── Load flyer ── */
    function loadTour(tourId) {
        body.innerHTML = '<div class="gt-modal-loading"><div class="gt-modal-spinner"></div></div>';
        openModal();

        var data = new FormData();
        data.append('action',  'gt_get_tour');
        data.append('tour_id', tourId);
        data.append('nonce',   gtAjax.nonce);

        fetch(gtAjax.ajaxurl, { method: 'POST', body: data })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res.success) {
                    body.innerHTML = res.data.html;
                    initTabs(body);
                    initReserveBtn(body, tourId);
                } else {
                    body.innerHTML = '<p style="color:#fff;padding:40px;text-align:center;">Could not load tour.</p>';
                }
            })
            .catch(function () {
                body.innerHTML = '<p style="color:#fff;padding:40px;text-align:center;">Network error.</p>';
            });
    }

    /* ── Tabs ── */
    function initTabs(container) {
        container.querySelectorAll('.gt-tab-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                container.querySelectorAll('.gt-tab-btn').forEach(function (b)   { b.classList.remove('active'); });
                container.querySelectorAll('.gt-tab-panel').forEach(function (p) { p.classList.remove('active'); });
                btn.classList.add('active');
                var panel = container.querySelector('#gt-panel-' + btn.dataset.tab);
                if (panel) panel.classList.add('active');
            });
        });
    }

    /* ── Reserve button → show booking form ── */
    function initReserveBtn(container, tourId) {
        var btn = container.querySelector('.gt-flyer__btn');
        if (!btn) return;

        // Read remaining spots from the button data attribute
        var spotsRemaining = btn.dataset.spotsRemaining !== '' ? parseInt(btn.dataset.spotsRemaining, 10) : null;

        btn.addEventListener('click', function (e) {
            e.preventDefault();
            showBookingForm(tourId, spotsRemaining);
        });
    }

    /* ══════════════════════════════════════════
       BOOKING FORM
    ══════════════════════════════════════════ */
    function showBookingForm(tourId, spotsRemaining) {
        // Slide the flyer out and form in
        var flyer = body.querySelector('.gt-flyer');
        if (flyer) {
            flyer.style.transition = 'opacity 0.25s ease, transform 0.25s ease';
            flyer.style.opacity    = '0';
            flyer.style.transform  = 'translateY(-12px)';
        }

        setTimeout(function () {
            body.innerHTML = buildFormHTML(tourId, spotsRemaining);
            wrap.scrollTop = 0;

            var form      = body.querySelector('#gt-booking-form');
            var backBtn   = body.querySelector('#gt-form-back');
            var formWrap  = body.querySelector('.gt-booking-wrap');

            // Fade form in
            requestAnimationFrame(function () {
                requestAnimationFrame(function () {
                    formWrap.style.opacity   = '1';
                    formWrap.style.transform = 'translateY(0)';
                });
            });

            // Back button — reload the flyer
            backBtn.addEventListener('click', function () {
                loadTour(tourId);
            });

            // Form submit
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                submitBooking(form, tourId);
            });

            // Live participant count × price
            initParticipantCalc(body);

        }, 250);
    }

    function buildFormHTML(tourId, spotsRemaining) {
        var maxParticipants = (spotsRemaining !== null && spotsRemaining > 0) ? spotsRemaining : 50;
        var spotsNote = (spotsRemaining !== null && spotsRemaining > 0)
            ? '<p class="gt-spots-note" style="font-size:12px;color:rgba(255,255,255,0.5);margin:4px 0 0;">Max ' + spotsRemaining + ' spot' + (spotsRemaining !== 1 ? 's' : '') + ' available</p>'
            : '';
        return (
            '<div class="gt-booking-wrap" style="opacity:0;transform:translateY(12px);transition:opacity 0.3s ease,transform 0.3s ease;">' +
                '<div class="gt-booking-header">' +
                    '<button class="gt-form-back" id="gt-form-back" aria-label="Back to tour">&#8592; Back to Tour</button>' +
                    '<h2 class="gt-booking-title">Reserve Your Spot</h2>' +
                    '<p class="gt-booking-sub">Fill in your details below. We\'ll reach out within 24 hours to confirm participant details and payment options.</p>' +
                '</div>' +
                '<form id="gt-booking-form" class="gt-booking-form" novalidate>' +
                    '<input type="hidden" name="tour_id" value="' + tourId + '">' +

                    '<div class="gt-form-grid">' +

                        '<div class="gt-form-group">' +
                            '<label>Full Name <span class="gt-required">*</span></label>' +
                            '<input type="text" name="name" placeholder="Sarah Johnson" required>' +
                        '</div>' +

                        '<div class="gt-form-group">' +
                            '<label>Email Address <span class="gt-required">*</span></label>' +
                            '<input type="email" name="email" placeholder="sarah@example.com" required>' +
                        '</div>' +

                        '<div class="gt-form-group">' +
                            '<label>Phone / WhatsApp</label>' +
                            '<input type="tel" name="phone" placeholder="+1 (555) 000-0000">' +
                        '</div>' +

                        '<div class="gt-form-group">' +
                            '<label>Number of Participants <span class="gt-required">*</span></label>' +
                            '<div class="gt-participant-wrap">' +
                                '<button type="button" class="gt-participant-btn" id="gt-dec">&#8722;</button>' +
                                '<input type="number" name="participants" id="gt-participants" value="1" min="1" max="' + maxParticipants + '" readonly>' +
                                '<button type="button" class="gt-participant-btn" id="gt-inc">&#43;</button>' +
                            '</div>' +
                            spotsNote +
                            '<p class="gt-price-calc" id="gt-price-calc"></p>' +
                        '</div>' +

                        '<div class="gt-form-group gt-form-group--full">' +
                            '<label>Message <span style="font-weight:400;color:rgba(255,255,255,0.35);">(optional)</span></label>' +
                            '<textarea name="message" rows="3" placeholder="Any special requirements, questions, or dates in mind..."></textarea>' +
                        '</div>' +

                    '</div>' +

                    '<div id="gt-form-feedback" class="gt-form-feedback" style="display:none;"></div>' +

                    '<button type="submit" class="gt-submit-btn" id="gt-submit-btn">' +
                        '<span class="gt-submit-label">Send Booking Request</span>' +
                        '<span class="gt-submit-spinner" style="display:none;"></span>' +
                    '</button>' +

                    '<p class="gt-form-note">&#128274; Your details are kept private and will only be used to process your booking.</p>' +

                '</form>' +
            '</div>'
        );
    }

    /* ── Participant counter + live price calc ── */
    function initParticipantCalc(container) {
        var input   = container.querySelector('#gt-participants');
        var dec     = container.querySelector('#gt-dec');
        var inc     = container.querySelector('#gt-inc');
        var calcEl  = container.querySelector('#gt-price-calc');

        // Try to read price from the flyer (not available after swap) — stored on tourId
        // We'll use a data attribute set during form build — skip if not found
        dec.addEventListener('click', function () {
            var val = parseInt(input.value, 10);
            if (val > 1) { input.value = val - 1; updateCalc(); }
        });
		inc.addEventListener('click', function () {
			var val = parseInt(input.value, 10);
			var max = parseInt(input.max, 10) || 50;  // read from the input's max attribute
			if (val < max) { input.value = val + 1; updateCalc(); }
		});
        input.addEventListener('change', updateCalc);

        function updateCalc() {
            if (!calcEl) return;
            var count = parseInt(input.value, 10) || 1;
            var price = parseFloat(calcEl.dataset.price || 0);
            if (price > 0) {
                var total = price * count;
                calcEl.textContent = 'Estimated total: $' + total.toLocaleString();
            }
        }
        updateCalc();
    }

    /* ── Form AJAX submission ── */
    function submitBooking(form, tourId) {
        var submitBtn   = form.querySelector('#gt-submit-btn');
        var label       = submitBtn.querySelector('.gt-submit-label');
        var spinner     = submitBtn.querySelector('.gt-submit-spinner');
        var feedback    = form.querySelector('#gt-form-feedback');

        // Basic validation
        var name  = form.querySelector('[name="name"]').value.trim();
        var email = form.querySelector('[name="email"]').value.trim();
        if (!name || !email) {
            showFeedback(feedback, 'error', 'Please fill in your name and email address.');
            return;
        }

        // Loading state
        submitBtn.disabled      = true;
        label.style.display     = 'none';
        spinner.style.display   = 'inline-block';
        feedback.style.display  = 'none';

        var data = new FormData(form);
        data.append('action',  'gt_submit_booking');
        data.append('nonce',   gtAjax.nonce);
        data.append('tour_id', tourId);

        fetch(gtAjax.ajaxurl, { method: 'POST', body: data })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                submitBtn.disabled    = false;
                label.style.display   = 'inline';
                spinner.style.display = 'none';

                if (res.success) {
                    showSuccess(form);
                } else {
                    showFeedback(feedback, 'error', res.data.message || 'Something went wrong. Please try again.');
                }
            })
            .catch(function () {
                submitBtn.disabled    = false;
                label.style.display   = 'inline';
                spinner.style.display = 'none';
                showFeedback(feedback, 'error', 'Network error. Please try again.');
            });
    }

    function showFeedback(el, type, msg) {
        el.className      = 'gt-form-feedback gt-feedback--' + type;
        el.textContent    = msg;
        el.style.display  = 'block';
        el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    function showSuccess(form) {
        var wrap = body.querySelector('.gt-booking-wrap');
        wrap.innerHTML =
            '<div class="gt-booking-success">' +
                '<div class="gt-success-icon">&#10003;</div>' +
                '<h2 class="gt-success-title">Request Sent!</h2>' +
                '<p class="gt-success-msg">Thank you for your booking request. We\'ve sent a confirmation to your email and our team will be in touch very soon with participant details and payment options.</p>' +
                '<button class="gt-success-close" onclick="document.getElementById(\'gt-modal-close\').click()">Close</button>' +
            '</div>';
    }

    /* ══════════════════════════════════════════
       LOAD MORE
    ══════════════════════════════════════════ */
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-tour-id]');
        if (btn && !btn.classList.contains('gt-load-more-btn')) {
            e.preventDefault();
            loadTour(btn.dataset.tourId);
        }
    });

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.gt-load-more-btn');
        if (!btn) return;

        var wrapper     = btn.closest('.gt-tours-wrapper');
        var grid        = wrapper.querySelector('.gt-tours-grid');
        var label       = btn.querySelector('.gt-load-more-label');
        var spinner     = btn.querySelector('.gt-load-more-spinner');
        var countEl     = wrapper.querySelector('.gt-load-more-count');
        var currentPage = parseInt(wrapper.dataset.currentPage, 10) || 1;
        var nextPage    = currentPage + 1;

        btn.disabled          = true;
        label.style.display   = 'none';
        spinner.style.display = 'inline-block';

        var data = new FormData();
        data.append('action',   'gt_load_more');
        data.append('nonce',    gtAjax.nonce);
        data.append('page',     nextPage);
        data.append('per_page', wrapper.dataset.perPage  || 6);
        data.append('featured', wrapper.dataset.featured || '');
        data.append('ids',      wrapper.dataset.ids      || '');

        fetch(gtAjax.ajaxurl, { method: 'POST', body: data })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res.success) return;

                var temp = document.createElement('div');
                temp.innerHTML = res.data.html;
                Array.from(temp.children).forEach(function (card) {
                    card.style.opacity   = '0';
                    card.style.transform = 'translateY(16px)';
                    card.style.transition = 'opacity 0.35s ease, transform 0.35s ease';
                    grid.appendChild(card);
                    requestAnimationFrame(function () {
                        requestAnimationFrame(function () {
                            card.style.opacity   = '1';
                            card.style.transform = 'translateY(0)';
                        });
                    });
                });

                wrapper.dataset.currentPage = nextPage;

                if (!res.data.has_more) {
                    btn.closest('.gt-load-more-wrap').style.display = 'none';
                } else {
                    var remaining = res.data.remaining;
                    btn.disabled          = false;
                    label.style.display   = 'inline';
                    spinner.style.display = 'none';
                    if (countEl) {
                        countEl.textContent = remaining + ' more tour' + (remaining !== 1 ? 's' : '') + ' available';
                    }
                }
            })
            .catch(function () {
                btn.disabled          = false;
                label.style.display   = 'inline';
                spinner.style.display = 'none';
            });
    });

})();