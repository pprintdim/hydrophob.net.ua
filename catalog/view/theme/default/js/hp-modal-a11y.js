/* hpModalA11y — спільна доступність попапів і бічних панелей.
   Що робить: тримає фокус усередині відкритого попапа (Tab/Shift+Tab циклюють),
   ставить початковий фокус і після закриття повертає його на елемент, з якого
   попап відкрили. Escape тут не обробляється — у кожної модалки він свій.

     hpModalA11y.open(el, { opener: Element, initialFocus: Element|selector|false })
     hpModalA11y.close(el, returnFocus = true)

   Кілька попапів одночасно (форма + код підтвердження) — стек: пастка діє
   лише для верхнього. Файл вантажиться ПЕРЕД script.js, щоб утиліта була
   доступна й меню, і всім модалкам. */
(function () {
    var FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), ' +
        'select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

    var stack = [];

    function isVisible(el) {
        return !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length);
    }

    function focusables(root) {
        return [].filter.call(root.querySelectorAll(FOCUSABLE), isVisible);
    }

    function top() {
        return stack.length ? stack[stack.length - 1] : null;
    }

    function onKeydown(e) {
        if (e.key !== 'Tab') return;

        var entry = top();
        if (!entry || !entry.el.isConnected) return;

        var list = focusables(entry.el);

        if (!list.length) {
            e.preventDefault();
            entry.el.focus();

            return;
        }

        var first = list[0];
        var last = list[list.length - 1];
        var active = document.activeElement;
        var inside = entry.el.contains(active);

        if (e.shiftKey) {
            if (!inside || active === first) {
                e.preventDefault();
                last.focus();
            }
        } else if (!inside || active === last) {
            e.preventDefault();
            first.focus();
        }
    }

    function open(el, opts) {
        if (!el) return;

        opts = opts || {};

        // повторний open того самого попапа не плодить записи у стеку
        stack = stack.filter(function (entry) { return entry.el !== el; });

        var opener = opts.opener || document.activeElement;
        if (!opener || opener === document.body || (el.contains(opener))) opener = null;

        stack.push({ el: el, opener: opener });

        if (stack.length === 1) {
            document.addEventListener('keydown', onKeydown, true);
        }

        // контейнер без фокусованих елементів має вміти прийняти фокус сам
        if (!el.hasAttribute('tabindex')) el.setAttribute('tabindex', '-1');

        if (opts.initialFocus === false) return;

        // затримка — попап може ще анімуватись/бути hidden у цей самий тік
        setTimeout(function () {
            if (top() && top().el !== el) return;

            var target = opts.initialFocus;

            if (typeof target === 'string') target = el.querySelector(target);
            if (!target || !isVisible(target)) target = focusables(el)[0] || el;

            try { target.focus({ preventScroll: true }); } catch (err) { target.focus(); }
        }, 60);
    }

    function close(el, returnFocus) {
        if (!el) return;

        var entry = null;

        stack = stack.filter(function (item) {
            if (item.el === el) { entry = item; return false; }

            return true;
        });

        if (!stack.length) {
            document.removeEventListener('keydown', onKeydown, true);
        }

        if (!entry || returnFocus === false) return;

        var opener = entry.opener;

        if (opener && opener.isConnected && isVisible(opener)) {
            try { opener.focus({ preventScroll: true }); } catch (err) { opener.focus(); }
        }
    }

    window.hpModalA11y = { open: open, close: close, focusables: focusables };
})();
