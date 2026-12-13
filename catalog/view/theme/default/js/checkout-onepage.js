/* Одностраничний чекаут: збираємо форму й проганяємо через стокові кроки
   OpenCart одним ланцюжком (адреса → доставка → оплата → підтвердження),
   як зроблено на hydrophob.net. */
(function () {
    var form = document.querySelector('[data-checkout-form]');
    if (!form || !window.hpCheckout) return;

    var C = window.hpCheckout;
    var destRef = '';   // ref відділення/поштомата — є лише тоді, коли пункт обрали зі списку підказок

    var errBox = form.querySelector('[data-checkout-error]');
    var submitBtn = form.querySelector('[data-checkout-submit]');
    var thanks = document.querySelector('[data-checkout-thanks]');

    var carrierSelect = form.querySelector('[name="shipping_method"]');
    var cityWrap = form.querySelector('[data-city-wrap]');
    var cityInput = form.querySelector('[data-city-input]');
    var cityList = form.querySelector('[data-city-list]');
    var typesWrap = form.querySelector('[data-dest-types]');
    var destWrap = form.querySelector('[data-dest-wrap]');
    var destLabel = form.querySelector('[data-dest-label]');
    var destInput = form.querySelector('[data-dest-input]');
    var destList = form.querySelector('[data-dest-list]');
    // доставка лише Новою Поштою — у відділення або поштомат (як на autochemicals)
    var DEST_TYPES = {
        novaposhta: ['branch', 'postomat']
    };

    function val(name) {
        var el = form.querySelector('[name="' + name + '"]');
        return el ? el.value.trim() : '';
    }

    /* Помилки — одним виглядом, як в інших формах магазину: червона рамка поля
       й текст .account__field-error під ним; зникають, щойно поле виправили. */
    function clearInvalid() {
        form.querySelectorAll('.is-invalid').forEach(function (el) { el.classList.remove('is-invalid'); });
        form.querySelectorAll('[data-field-error]').forEach(function (el) { el.hidden = true; });
    }

    // блок, у якому живе поле: .account__field, а для прапорців/радіо — їхня мітка чи група
    function fieldHost(field) {
        return field.closest('.account__field')
            || field.closest('.checkout__dest-types, .checkout__block-payments')
            || field.closest('label')
            || field;
    }

    // текст помилки під полем (той самий .account__field-error, що й у кабінеті)
    function fieldMessage(field, text) {
        var host = fieldHost(field);
        var inside = host.classList.contains('account__field') || host.classList.contains('checkout__dest-types') || host.classList.contains('checkout__block-payments');
        var box = inside ? host.querySelector(':scope > [data-field-error]') : (host.nextElementSibling && host.nextElementSibling.hasAttribute('data-field-error') ? host.nextElementSibling : null);

        if (!box) {
            box = document.createElement('div');
            box.className = 'account__field-error';
            box.setAttribute('data-field-error', '');
            box.setAttribute('role', 'alert');

            // під самим полем — вище за підказку й плашку «увійдіть / створіть кабінет»
            var after = inside ? host.querySelector(':scope > .checkout__hint, :scope > [data-co-callout]') : null;

            if (after) host.insertBefore(box, after);
            else if (inside) host.appendChild(box);
            else host.insertAdjacentElement('afterend', box);
        }

        if (field.id) box.id = field.id + '-error';
        box.textContent = text;
        box.hidden = false;
    }

    function setInvalid(field, text) {
        field.classList.add('is-invalid');
        field.setAttribute('aria-invalid', 'true');

        var host = fieldHost(field);
        if (host !== field && !host.classList.contains('account__field')) host.classList.add('is-invalid');

        // маска телефону: рамку малюємо й на обгортці .iti
        var iti = field.closest('.iti');
        if (iti) iti.classList.add('has-error');

        if (text) fieldMessage(field, text);
    }

    function hideFieldMessage(field) {
        var host = fieldHost(field);
        var inside = host.classList.contains('account__field') || host.classList.contains('checkout__dest-types') || host.classList.contains('checkout__block-payments');
        var box = inside ? host.querySelector(':scope > [data-field-error]') : (host.nextElementSibling && host.nextElementSibling.hasAttribute('data-field-error') ? host.nextElementSibling : null);

        if (box) box.hidden = true;
        field.classList.remove('is-invalid');
        field.removeAttribute('aria-invalid');
        if (host !== field) host.classList.remove('is-invalid');

        var iti = field.closest('.iti');
        if (iti) iti.classList.remove('has-error');
    }

    function toast(text) {
        if (window.hpNotify) window.hpNotify(text, 'error');
    }

    // перше невалідне поле: плавно до нього (з запасом під липку шапку) і фокус
    function goTo(field) {
        if (!field) return;

        var target = field.offsetParent === null ? fieldHost(field) : field;
        var top = target.getBoundingClientRect().top + window.pageYOffset - 140;

        window.scrollTo({ top: top < 0 ? 0 : top, behavior: 'smooth' });
        setTimeout(function () {
            if (field.focus) { try { field.focus({ preventScroll: true }); } catch (e) { field.focus(); } }
        }, 350);
    }

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /* --- перемикання полів під обраного перевізника --- */
    function currentCarrier() {
        return carrierSelect.value.split('.')[1] || '';
    }

    /* --- без реєстрації / вхід у наявний акаунт (за бажанням) --- */
    var authTabs = form.querySelector('[data-auth-tabs]');
    var authHint = form.querySelector('[data-auth-hint]');
    var authLogin = form.querySelector('[data-auth-login]');
    var authMode = 'register';

    function syncAuth() {
        if (!authTabs) return;

        var login = (authMode === 'login');

        form.querySelectorAll('[data-auth-field="register"]').forEach(function (box) {
            box.hidden = login;

            box.querySelectorAll('input').forEach(function (input) {
                // Чіпаємо лише справжні поля форми: intl-tel-input додає сюди
                // власний пошук країни без name, і позначка required на ньому
                // ламала reportValidity («invalid form control is not focusable»).
                if (!input.name || input.type === 'hidden') return;

                input.required = !login && input.name !== 'lastname';
                input.disabled = login;
            });
        });

        authTabs.querySelectorAll('[data-auth-mode]').forEach(function (tab) {
            tab.classList.toggle('is-active', tab.getAttribute('data-auth-mode') === authMode);
        });

        authHint.textContent = login ? (C.text.hintLogin || '') : (C.text.hintRegister || '');

        // гостю пошта необовʼязкова (оформлення без реєстрації), для входу — потрібна
        form.querySelectorAll('[data-auth-optional]').forEach(function (mark) { mark.hidden = login; });
        authLogin.hidden = !login;

        // у режимі входу пошта й кнопка коду стоять в одному рядку
        authLogin.closest('.checkout__block').classList.toggle('is-login', login);

        submitBtn.closest('.account__actions').hidden = login;
    }

    if (authTabs) {
        authTabs.addEventListener('click', function (e) {
            var tab = e.target.closest('[data-auth-mode]');
            if (!tab) return;

            authMode = tab.getAttribute('data-auth-mode');
            errBox.hidden = true;
            syncAuth();
        });

        // вхід: код на пошту, після підтвердження сторінка перезавантажується
        // вже із залогіненим покупцем і заповненими контактами
        form.querySelector('[data-auth-send-code]').addEventListener('click', function () {
            var btn = this;
            var email = val('email');

            if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(email)) {
                showError(C.text.email || C.text.common, { email: C.text.email || C.text.common });
                return;
            }

            if (!window.hpOtpStart) { showError(C.text.common); return; }

            btn.disabled = true;

            window.hpOtpStart({ type: 'login', email: email, title: C.otpTitle || '' }, function () {
                window.location.reload();
            }).then(function (json) {
                btn.disabled = false;

                if (json && (json.error || json.errors)) {
                    // спільна форма відповіді групи
                    var fields = (json.errors && typeof json.errors === 'object')
                        ? json.errors
                        : (json.error && typeof json.error === 'object' ? json.error : {});
                    var keys = Object.keys(fields);
                    var text = (typeof json.error === 'string' && json.error)
                        || (keys.length ? fields[keys[0]] : C.text.common);

                    showError(text, fields);
                }
            }).catch(function () {
                btn.disabled = false;
                showError(C.text.common);
            });
        });

        syncAuth();
    }

    function destType() {
        var checked = form.querySelector('[name="dest_type"]:checked');
        return checked ? checked.value : 'branch';
    }

    // «Відділення» і «Адреса» — одне поле: змінюємо лише підпис,
    // а автокомпліт вмикаємо тільки там, де є що підказувати
    function syncFields() {
        var carrier = currentCarrier();
        var allowed = DEST_TYPES[carrier] || DEST_TYPES.novaposhta;

        // показуємо лише ті способи, що є в цього перевізника
        typesWrap.hidden = (allowed.length < 2);

        form.querySelectorAll('[data-dest-option]').forEach(function (opt) {
            var code = opt.getAttribute('data-dest-option');
            var ok = allowed.indexOf(code) > -1;

            opt.hidden = !ok;

            if (!ok && opt.querySelector('input').checked) {
                var first = form.querySelector('[data-dest-option="' + allowed[0] + '"] input');
                if (first) first.checked = true;
            }
        });

        var type = destType();

        cityWrap.hidden = false;
        // поле відділення/поштомата зʼявляється лише після вибору міста
        destWrap.hidden = cityInput.value.trim().length < 2;

        cityInput.required = true;
        destInput.required = !destWrap.hidden;

        destLabel.textContent = C.labels[type] || C.labels.branch;
        destInput.placeholder = C.placeholders[type] || '';
        destInput.setAttribute('data-suggest', directory() ? '1' : '0');

        if (!directory()) destList.hidden = true;
    }

    carrierSelect.addEventListener('change', function () {
        destInput.value = '';
        destRef = '';
        destList.hidden = true;
        syncFields();
    });

    form.querySelectorAll('[name="dest_type"]').forEach(function (r) {
        r.addEventListener('change', function () {
            destInput.value = '';
            destRef = '';
            syncFields();
        });
    });

    // зі збереженої адреси підставляємо спосіб отримання, а не тільки текст
    if (C.defaultDestType) {
        var preset = form.querySelector('[data-dest-option="' + C.defaultDestType + '"] input');
        if (preset) preset.checked = true;
    }

    syncFields();

    /* --- автокомпліт міста й відділення: живі довідники, як на autochemicals ---
       Міста: для Meest — довідник Meest, для решти (НП, Укрпошта, курʼєр) — довідник НП
       (checkout/novaposhta). Відділення/поштомати підказують НП і Meest; Укрпошта —
       індекс або номер відділення вручну, курʼєр — адреса вручну. */
    var cityRef = '';   // ref міста в довіднику, з якого його обрали
    var citySrc = '';   // 'novaposhta' | 'meest'

    function citySource() {
        return currentCarrier() === 'meest' ? 'meest' : 'novaposhta';
    }

    // довідник відділень: лише НП і Meest і лише для відділення/поштомата
    function directory() {
        var carrier = currentCarrier();
        if (carrier !== 'novaposhta' && carrier !== 'meest') return '';
        return destType() === 'courier' ? '' : carrier;
    }

    function withQuery(base, params) {
        var parts = Object.keys(params).map(function (k) {
            return k + '=' + encodeURIComponent(params[k] == null ? '' : params[k]);
        });
        return base + (base.indexOf('?') > -1 ? '&' : '?') + parts.join('&');
    }

    function getJSON(url) {
        return fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json(); })
            .then(function (data) { return Array.isArray(data) ? data : []; })
            .catch(function () { return []; });
    }

    // «м. Київ, Київська обл.» → «київ» — для звірки введеного міста з довідником
    function plainCity(s) {
        return String(s || '').toLowerCase().split(',')[0].replace(/^(м\.|с\.|смт\.?|селище|село)\s*/, '').trim();
    }

    function fetchCities(q) {
        var src = citySource();
        var url = withQuery(src === 'meest' ? C.meestUrl : C.npUrl, { action: 'cities', q: q });

        return getJSON(url).then(function (items) {
            return items.map(function (it) {
                var name = String(it.name || '');
                var label = String(it.label || '');
                var sub = (label && label !== name && label.indexOf(name) === 0) ? label.slice(name.length).replace(/^[,\s]+/, '') : '';

                return { value: name, text: name, sub: sub, ref: it.ref || '', src: src };
            }).filter(function (it) { return it.value !== ''; });
        });
    }

    // місто набрали вручну або підставили зі збереженої адреси — шукаємо його ref
    function ensureCityRef() {
        var src = citySource();
        var name = cityInput.value.trim();

        if (cityRef && citySrc === src) return Promise.resolve(cityRef);
        if (name.length < 2) return Promise.resolve('');

        var want = plainCity(name);

        return fetchCities(want || name).then(function (items) {
            var hit = null;

            items.some(function (it) {
                if (plainCity(it.value) === want) { hit = it; return true; }
                return false;
            });

            if (hit && cityInput.value.trim() === name) {
                cityRef = hit.ref;
                citySrc = hit.src;
            }

            return hit ? hit.ref : '';
        });
    }

    function fetchDest(q) {
        var dir = directory();
        if (!dir) return Promise.resolve([]);

        var type = destType();

        return ensureCityRef().then(function (ref) {
            var city = cityInput.value.trim();
            var url;

            if (dir === 'meest') {
                // Meest шукає і за назвою міста, тож ref не обовʼязковий
                if (!ref && city.length < 2) return [];
                url = withQuery(C.meestUrl, { action: 'branches', type: type, city_ref: ref, city: city, q: q });
            } else {
                if (!ref) return [];
                url = withQuery(C.npUrl, { action: 'warehouses', type: type, city_ref: ref, q: q });
            }

            return getJSON(url).then(function (items) {
                return items.map(function (it) {
                    var name = String(it.name || '');
                    var i = name.indexOf(':');

                    return { value: name, text: i > -1 ? name.slice(0, i) : name, sub: i > -1 ? name.slice(i + 1).trim() : '', ref: it.ref || '' };
                }).filter(function (it) { return it.value !== ''; });
            });
        });
    }

    // Список підказок під полем: дебаунс, ↑/↓/Enter/Esc, вибір кліком
    // (mousedown не забирає фокус із поля, тож вибір не губиться на blur).
    function bindSuggest(input, list, opts) {
        if (!input || !list) return null;

        var timer = null;
        var seq = 0;
        var items = [];
        var active = -1;

        input.setAttribute('aria-autocomplete', 'list');

        function close() {
            list.hidden = true;
            active = -1;
        }

        function highlight(i) {
            var btns = list.querySelectorAll('.checkout__suggest-item');
            if (!btns.length) return;

            if (i < 0) i = btns.length - 1;
            if (i >= btns.length) i = 0;
            active = i;

            btns.forEach(function (b, n) { b.classList.toggle('is-active', n === active); });
            btns[active].scrollIntoView({ block: 'nearest' });
        }

        function pick(i) {
            var it = items[i];
            if (!it) return;

            input.value = it.value;
            input.classList.remove('is-invalid');
            close();

            if (opts.onPick) opts.onPick(it);
        }

        function render(found) {
            items = found;
            active = -1;

            if (!items.length || document.activeElement !== input) { close(); return; }

            list.innerHTML = items.map(function (it, i) {
                return '<button type="button" class="checkout__suggest-item" tabindex="-1" data-i="' + i + '">' +
                    esc(it.text) + (it.sub ? '<small>' + esc(it.sub) + '</small>' : '') + '</button>';
            }).join('');

            list.hidden = false;
        }

        function request() {
            clearTimeout(timer);

            var q = input.value.trim();

            if (!opts.enabled() || q.length < opts.minLength) {
                seq++;
                close();
                return;
            }

            timer = setTimeout(function () {
                var my = ++seq;

                opts.source(q).then(function (found) {
                    if (my === seq) render(found);
                });
            }, 250);
        }

        list.addEventListener('mousedown', function (e) {
            if (e.target.closest('.checkout__suggest-item')) e.preventDefault();
        });

        list.addEventListener('click', function (e) {
            var btn = e.target.closest('.checkout__suggest-item');
            if (btn) pick(parseInt(btn.getAttribute('data-i'), 10));
        });

        input.addEventListener('input', function () {
            if (opts.onType) opts.onType();
            request();
        });

        input.addEventListener('focus', request);

        input.addEventListener('keydown', function (e) {
            if (list.hidden) {
                if (e.key === 'ArrowDown') { e.preventDefault(); request(); }
                return;
            }

            if (e.key === 'ArrowDown') { e.preventDefault(); highlight(active + 1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); highlight(active < 0 ? -1 : active - 1); }
            else if (e.key === 'Enter') {
                e.preventDefault();
                pick(active > -1 ? active : (items.length === 1 ? 0 : -1));
            }
            else if (e.key === 'Escape') { e.preventDefault(); close(); }
            else if (e.key === 'Tab') { close(); }
        });

        input.addEventListener('blur', function () {
            setTimeout(function () { if (document.activeElement !== input) close(); }, 150);
        });

        return { close: close };
    }

    var citySuggest = bindSuggest(cityInput, cityList, {
        minLength: 2,
        enabled: function () { return currentCarrier() !== 'pickup'; },
        source: fetchCities,
        // будь-яка правка тексту скидає вибір: місто (і відділення в ньому) — лише зі списку
        onType: function () { cityRef = ''; citySrc = ''; destRef = ''; },
        onPick: function (it) {
            cityRef = it.ref;
            citySrc = it.src;
            destInput.value = '';
            destRef = '';
            hideFieldMessage(cityInput);
            syncFields();

            // місто обране — одразу пропонуємо відділення (або курʼєрську адресу)
            if (!destWrap.hidden) destInput.focus();
        }
    });

    // показ/приховання поля призначення в міру набору міста
    cityInput.addEventListener('input', syncFields);

    // місто вже обране — відділення показуємо з порожнім полем, одразу списком
    var destSuggest = bindSuggest(destInput, destList, {
        minLength: 0,
        enabled: function () { return !!directory() && !destWrap.hidden; },
        source: fetchDest,
        // відділення/поштомат — лише зі списку: правка тексту скидає вибір
        onType: function () { destRef = ''; },
        onPick: function (it) { destRef = it.ref || ''; hideFieldMessage(destInput); }
    });

    // ref міста належить довіднику одного перевізника — для іншого він нічого не означає
    carrierSelect.addEventListener('change', function () {
        if (citySrc && citySrc !== citySource()) { cityRef = ''; citySrc = ''; }
        destRef = '';
        if (citySuggest) citySuggest.close();
        if (destSuggest) destSuggest.close();
    });

    /* --- «Замовлення отримає інша людина» --- */
    (function () {
        var toggle = form.querySelector('[data-checkout-recipient]');
        var fields = form.querySelector('[data-checkout-recipient-fields]');

        if (!toggle || !fields) return;

        toggle.addEventListener('change', function () {
            fields.hidden = !toggle.checked;
        });
    })();

    /* --- перевірка полів (як на autochemicals, 7bada47) ---
       Помилку показуємо лише в полі, яке людина вже покинула (blur/change), або
       одразу всі — після кліку «Підтвердити». Кнопка ніколи не блокується
       перевіркою: на клік показуємо всі помилки разом і ведемо до першої. */
    var NAME_RE = /^[A-Za-zА-ЯЁІЇЄҐа-яёіїєґ][A-Za-zА-ЯЁІЇЄҐа-яёіїєґ'’ʼ`\- ]{0,30}[A-Za-zА-ЯЁІЇЄҐа-яёіїєґ]$/;
    var EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

    function visible(el) {
        return !!el && !el.disabled && el.offsetParent !== null;
    }

    // повний номер через intl-tel-input: utils уже є — його перевірка (мобільний
    // номер обраної країни), інакше — довжина національного номера під маску
    function phoneValid(el) {
        if (!el) return false;

        var raw = el.value.replace(/\D/g, '');
        if (!raw) return false;

        if (el._iti) {
            var ok = null;

            try { ok = el._iti.isValidNumber(); } catch (e) { ok = null; }
            if (ok === true || ok === false) return ok;

            var iso = '';
            try { iso = el._iti.getSelectedCountryData().iso2; } catch (e) { iso = ''; }

            if (iso === 'ua') return raw.replace(/^0/, '').length === 9;
            if (el._maxDigits) return raw.length === el._maxDigits;
        }

        var full = (window.hpPhoneValue ? window.hpPhoneValue(el) : el.value).replace(/\D/g, '');
        return full.length >= 10 && full.length <= 15;
    }

    function check(el, ok, text, all) {
        if (!el) return true;

        if (ok) {
            hideFieldMessage(el);
            return true;
        }

        if (all || el.hasAttribute('data-touched')) setInvalid(el, text);
        return false;
    }

    // all = натиснули «Підтвердити»: показуємо всі помилки; інакше — лише в чіпаних полях.
    // Повертає перше невалідне поле (або null).
    function validate(all) {
        if (authMode === 'login') return null;

        var first = null;

        function rule(el, ok, text) {
            if (!el || (!visible(el) && !(el._iti && visible(el.closest('.iti'))))) {
                if (el) hideFieldMessage(el);
                return;
            }

            if (!check(el, ok, text, all) && !first) first = el;
        }

        var fn = form.querySelector('[name="firstname"]');
        var ln = form.querySelector('[name="lastname"]');
        var tel = form.querySelector('[name="telephone"]');
        var mail = form.querySelector('[name="email"]');

        rule(fn, fn && NAME_RE.test(fn.value.trim()), C.text.firstname);
        rule(ln, ln && (!ln.value.trim() || NAME_RE.test(ln.value.trim())), C.text.lastname);
        rule(tel, phoneValid(tel), C.text.phone);
        rule(mail, mail && (!mail.value.trim() || EMAIL_RE.test(mail.value.trim())), C.text.emailFormat || C.text.email);

        // місто й відділення/поштомат — лише обрані зі списку підказок
        var cityVal = cityInput.value.trim();
        rule(cityInput, !!cityVal && !!cityRef && citySrc === citySource(), cityVal ? (C.text.cityPick || C.text.city) : C.text.city);

        if (!destWrap.hidden) {
            var destVal = destInput.value.trim();
            var emptyText = destType() === 'postomat' ? C.text.postomat : C.text.warehouse;
            rule(destInput, !!destVal && (!directory() || !!destRef), destVal ? (C.text.pointPick || emptyText) : emptyText);
        } else {
            hideFieldMessage(destInput);
        }

        var recipientToggle = form.querySelector('[data-checkout-recipient]');

        if (recipientToggle && recipientToggle.checked) {
            var rf = form.querySelector('[name="recipient_firstname"]');
            var rl = form.querySelector('[name="recipient_lastname"]');
            var rp = form.querySelector('[name="recipient_phone"]');

            rule(rf, rf && NAME_RE.test(rf.value.trim()), C.text.firstname);
            rule(rl, rl && (!rl.value.trim() || NAME_RE.test(rl.value.trim())), C.text.lastname);
            rule(rp, phoneValid(rp), C.text.phone);
        }

        var agree = form.querySelector('[name="agreement"]');
        if (agree) {
            if (!check(agree, agree.checked, C.text.agreement, all) && !first) first = agree;
        }

        return first;
    }

    // поле, яке людина вже покинула (або змінила), перевіряємо одразу; порожні нові — лише на «Підтвердити»
    form.addEventListener('focusout', function (e) {
        var el = e.target;
        if (!el.name || el.type === 'hidden') return;

        // вибір із підказок не забирає фокус, а Tab із поля міста — так:
        // даємо підказці закритись і лише тоді перевіряємо
        el.setAttribute('data-touched', '1');
        setTimeout(function () { validate(false); }, 180);
    });

    form.addEventListener('change', function (e) {
        var el = e.target;
        if (el.name && el.type !== 'hidden') el.setAttribute('data-touched', '1');
        validate(false);
    });

    // правка тексту: помилка зникає, щойно поле стало правильним
    form.addEventListener('input', function () { validate(false); });

    // зміна країни в масці телефону теж перевіряє номер
    form.querySelectorAll('input[type="tel"]').forEach(function (el) {
        el.addEventListener('countrychange', function () { validate(false); });
    });

    // уже заповнені поля (з кабінету) вважаємо «чіпаними» — їхні помилки видно одразу
    form.querySelectorAll('input[name="firstname"], input[name="lastname"], input[name="telephone"], input[name="email"]').forEach(function (el) {
        if (el.value.trim()) el.setAttribute('data-touched', '1');
    });

    /* --- відправка: один POST, спільний контракт групи ---
       checkout/checkout/confirm повертає {success,order_id} або
       {error,errors:{поле}}. Ключі errors — спільний словник
       (name/phone/email/city/pickup/shipping/payment/agreement/recipient_*)
       плюс firstname/lastname/dest_type. */
    var FIELD_MAP = {
        name: 'firstname',
        phone: 'telephone',
        pickup: 'destination',
        shipping: 'shipping_method',
        payment: 'payment_method'
    };

    function markServerErrors(errors) {
        clearInvalid();
        if (!errors || typeof errors !== 'object') return null;

        var first = null;

        Object.keys(errors).forEach(function (key) {
            var field = form.querySelector('[name="' + (FIELD_MAP[key] || key) + '"]')
                || form.querySelector('[name="' + key + '"]');
            if (!field || field.type === 'hidden') return;

            setInvalid(field, typeof errors[key] === 'string' ? errors[key] : '');

            if (!first) first = field;
        });

        return first;
    }

    // помилки сервера: під поля, загальний текст — тостом (і рядком над формою, якщо поля нема)
    function fail(message, errors) {
        var field = markServerErrors(errors);

        submitBtn.disabled = false;

        if (field) {
            errBox.hidden = true;
            toast(message || C.text.fill);
            goTo(field);
            return;
        }

        errBox.textContent = message || C.text.common;
        errBox.hidden = false;
        toast(message || C.text.common);
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    // спільний вхід для гілки «Я вже маю акаунт»
    function showError(message, errors) {
        fail(message, errors);
    }

    submitBtn.addEventListener('click', function () {
        if (submitBtn.disabled) return;

        errBox.hidden = true;

        // спершу перевіряємо поля: усі помилки разом, фокус на перше — кнопка ніколи не «мертва»
        var bad = validate(true);

        if (bad) {
            toast(C.text.fill);
            goTo(bad);
            return;
        }

        var type = destType();
        var city = cityInput.value.trim();
        var destination = destInput.value.trim();

        // спосіб отримання видно в замовленні окремим рядком адреси
        // (довідник уже віддає «Відділення №1: …» / «Поштомат …» — не дублюємо)
        if (destination && C.labels[type] && destination.toLowerCase().indexOf(C.labels[type].toLowerCase()) !== 0) {
            destination = C.labels[type] + ': ' + destination;
        }

        var telephone = form.querySelector('[name="telephone"]');
        var payment = form.querySelector('[name="payment_method"]:checked');

        var payload = {
            firstname: val('firstname'),
            lastname: val('lastname'),
            email: val('email'),
            telephone: window.hpPhoneValue ? window.hpPhoneValue(telephone) : telephone.value.trim(),
            city: city,
            city_ref: cityRef,
            pickup: destination,
            warehouse_ref: directory() ? destRef : '',
            dest_type: type,
            shipping: carrierSelect.value,
            payment: payment ? payment.value : '',
            comment: val('comment'),
            agreement: form.querySelector('[name="agreement"]') && form.querySelector('[name="agreement"]').checked ? '1' : ''
        };

        var recipientToggle = form.querySelector('[data-checkout-recipient]');

        if (recipientToggle && recipientToggle.checked) {
            var recipientPhone = form.querySelector('[name="recipient_phone"]');

            payload.other_recipient = '1';
            payload.recipient_firstname = val('recipient_firstname');
            payload.recipient_lastname = val('recipient_lastname');
            payload.recipient_phone = window.hpPhoneValue ? window.hpPhoneValue(recipientPhone) : (recipientPhone ? recipientPhone.value.trim() : '');
        }

        // блокуємо лише на час запиту — від подвійного кліку
        submitBtn.disabled = true;

        fetch('index.php?route=checkout/checkout/confirm', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: new URLSearchParams(payload)
        }).then(function (r) {
            return r.json();
        }).then(function (json) {
            if (json.error) {
                fail(json.error, json.errors);
                return;
            }

            window.location.href = json.success;
        }).catch(function () {
            fail(C.text.common);
        });
    });

    /* --- пропозиція увійти / створити кабінет (account/checkout_auth, як на autochemicals 8bbe78e) ---
       На blur телефону/пошти сервер каже: «ця пошта вже клієнт — увійдіть» або «3-тє замовлення —
       створіть кабінет». Плашка під полем, фокус не перехоплюємо; «Продовжити без входу» / «Не зараз»
       ховає її до кінця сесії вкладки. Після входу сторінка перезавантажується — чекаут підставляє дані
       кабінету, тост показуємо вже після перезавантаження. */
    (function () {
        var T = C.coAuth;
        if (!T || C.logged || !window.hpOtpStart) return;

        var tel = form.querySelector('[name="telephone"]');
        var mail = form.querySelector('[name="email"]');
        var boxes = {
            telephone: form.querySelector('[data-co-callout="telephone"]'),
            email: form.querySelector('[data-co-callout="email"]')
        };

        if (!tel || !mail || !boxes.telephone || !boxes.email) return;

        var KEY = 'hpCoAuthOff';
        var last = '';
        var timer = null;
        var state = null;

        function off() {
            try { return sessionStorage.getItem(KEY) === '1'; } catch (e) { return false; }
        }

        function route(action) {
            return 'index.php?route=account/checkout_auth/' + action;
        }

        function post(action, data) {
            var body = new URLSearchParams();

            Object.keys(data || {}).forEach(function (k) {
                if (data[k] !== undefined && data[k] !== null) body.append(k, data[k]);
            });

            return fetch(route(action), {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (r) { return r.json(); });
        }

        function phoneVal() {
            return window.hpPhoneValue ? window.hpPhoneValue(tel) : tel.value.trim();
        }

        function hide() {
            ['telephone', 'email'].forEach(function (k) {
                boxes[k].hidden = true;
                boxes[k].innerHTML = '';
            });
        }

        // %s → замаскована пошта жирним; решта тексту — як текст
        function fill(text, masked) {
            var parts = String(text || '').split('%s');
            var out = esc(parts[0]);

            if (parts.length > 1) out += '<b>' + esc(masked) + '</b>' + esc(parts.slice(1).join('%s'));

            return out;
        }

        function render(json) {
            hide();
            state = json;

            if (!json || !json.action || json.action === 'none' || off()) return;

            var login = json.action === 'login';
            var where = json.source === 'typed' ? boxes.email : boxes.telephone;
            var text;
            var btn;

            if (login) {
                text = json.source === 'typed' ? esc(T.login_text) : fill(T.login_found_text, json.masked_email);
                btn = T.login_btn;
            } else if (json.source === 'orders') {
                text = fill(T.suggest_found, json.masked_email);
                btn = T.create_btn;
            } else if (json.source === 'typed') {
                text = esc(T.suggest_typed);
                btn = T.create_btn;
            } else {
                text = esc(T.suggest_none);
                btn = T.send_create;
            }

            where.innerHTML =
                '<p class="checkout__callout-title">' + esc(login ? T.login_title : T.suggest_title) + '</p>' +
                '<p class="checkout__callout-text">' + text + '</p>' +
                '<div class="checkout__callout-acts">' +
                    '<button type="button" class="btn-2 checkout__callout-go" data-co-go>' + esc(btn) + '</button>' +
                    (json.source === 'orders' ? '<button type="button" class="checkout__callout-link" data-co-other>' + esc(T.other_email) + '</button>' : '') +
                    '<button type="button" class="checkout__callout-link" data-co-off>' + esc(login ? T.guest : T.later) + '</button>' +
                '</div>';
            where.hidden = false;
        }

        function ask() {
            if (off() || authMode === 'login') return;

            var data = {
                telephone: phoneVal(),
                email: mail.value.trim(),
                firstname: val('firstname'),
                lastname: val('lastname')
            };
            var sig = data.telephone.replace(/\D/g, '').slice(-9) + '|' + data.email.toLowerCase();

            if (sig === last || (sig.length < 10 && !data.email)) return;
            last = sig;

            post('check', data).then(render).catch(function () {});
        }

        function soon() {
            clearTimeout(timer);
            timer = setTimeout(ask, 350);
        }

        tel.addEventListener('blur', soon);
        tel.addEventListener('change', soon);
        mail.addEventListener('blur', soon);
        mail.addEventListener('change', soon);

        // перемкнулись на «Я вже маю акаунт» — плашка зайва, там свій вхід за кодом
        if (authTabs) {
            authTabs.addEventListener('click', function () {
                if (authMode === 'login') hide();
                last = '';
            });
        }

        function done(json) {
            if (window.hpNotifyLater && json && typeof json.success === 'string') window.hpNotifyLater(json.success, 'ok');
            window.location.reload();
        }

        // вибір між розбіжними даними з минулих замовлень (після підтвердження пошти)
        function openChoice(res) {
            var modal = document.createElement('div');
            modal.className = 'otp-modal co-choice-modal';
            modal.setAttribute('role', 'dialog');
            modal.setAttribute('aria-modal', 'true');
            modal.setAttribute('aria-label', res.title || '');

            var html = '<div class="otp-modal__dialog">' +
                '<p class="otp-modal__title">' + esc(res.title) + '</p>' +
                '<p class="otp-modal__text">' + esc(res.text) + '</p>';

            Object.keys(res.choose || {}).forEach(function (field) {
                html += '<fieldset class="co-choice"><legend>' + esc((res.labels || {})[field] || field) + '</legend>';

                res.choose[field].forEach(function (value, i) {
                    html += '<label class="co-choice__opt"><input type="radio" name="co_choice_' + esc(field) + '" value="' + esc(value) + '"' + (i === 0 ? ' checked' : '') + '><span>' + esc(value) + '</span></label>';
                });

                html += '</fieldset>';
            });

            html += '<p class="otp-modal__error" data-co-choice-error hidden></p>' +
                '<div class="otp-modal__actions"><button type="button" class="btn-2" data-co-choice-submit>' + esc(res.button) + '</button></div>' +
                '</div>';

            modal.innerHTML = html;
            document.body.appendChild(modal);
            document.documentElement.style.overflow = 'hidden';
            if (window.hpModalA11y) window.hpModalA11y.open(modal, { initialFocus: false });

            setTimeout(function () {
                var f = modal.querySelector('input:checked');
                if (f) f.focus();
            }, 60);

            var submit = modal.querySelector('[data-co-choice-submit]');
            var err = modal.querySelector('[data-co-choice-error]');

            // закрили без вибору — лишаємось гостем, сторінку не чіпаємо
            function closeChoice() {
                if (!modal.parentNode) return;
                if (window.hpModalA11y) window.hpModalA11y.close(modal);
                modal.parentNode.removeChild(modal);
                document.documentElement.style.overflow = '';
                document.removeEventListener('keydown', onKey);
            }

            function onKey(e) {
                if (e.key === 'Escape') closeChoice();
            }

            document.addEventListener('keydown', onKey);
            modal.addEventListener('click', function (e) {
                if (e.target === modal) closeChoice();
            });

            submit.addEventListener('click', function () {
                var data = {};

                Object.keys(res.choose || {}).forEach(function (field) {
                    var r = modal.querySelector('input[name="co_choice_' + field + '"]:checked');
                    if (r) data['choice[' + field + ']'] = r.value;
                });

                submit.disabled = true;
                err.hidden = true;

                post('finish', data).then(function (r) {
                    if (r && r.error) {
                        submit.disabled = false;
                        err.textContent = r.error;
                        err.hidden = false;
                        return;
                    }

                    done(r);
                }).catch(function () {
                    submit.disabled = false;
                    err.textContent = C.text.common;
                    err.hidden = false;
                });
            });
        }

        function start(btn) {
            var typed = !state || state.source !== 'orders';
            var email = typed ? mail.value.trim() : '';

            if (typed && !EMAIL_RE.test(email)) {
                mail.setAttribute('data-touched', '1');
                setInvalid(mail, T.need_email);
                goTo(mail);
                return;
            }

            btn.disabled = true;

            var data = typed ? { email: email } : {};

            window.hpOtpStart(Object.assign({ title: T.code_title }, data), done, {
                sendRoute: 'account/checkout_auth/sendCode',
                verifyRoute: 'account/checkout_auth/verifyCode',
                onChoose: openChoice
            }).then(function (json) {
                btn.disabled = false;

                if (json && json.error) toast(typeof json.error === 'string' ? json.error : C.text.common);
            }).catch(function () {
                btn.disabled = false;
                toast(C.text.common);
            });
        }

        form.addEventListener('click', function (e) {
            var go = e.target.closest('[data-co-go]');
            var other = e.target.closest('[data-co-other]');
            var no = e.target.closest('[data-co-off]');

            if (go) {
                e.preventDefault();
                start(go);
            }

            if (other) {
                e.preventDefault();
                state = { action: 'suggest', source: 'typed' };
                hide();
                last = '';
                mail.focus();
            }

            if (no) {
                e.preventDefault();
                try { sessionStorage.setItem(KEY, '1'); } catch (er) { /* noop */ }
                hide();
            }
        });
    })();
})();
