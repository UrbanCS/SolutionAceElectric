'use strict';

(() => {
    const headerLabels = document.querySelectorAll('.ace-nav [data-ace-label-en][data-ace-label-fr]');
    const form = document.querySelector('form[data-ace-login-labels]');
    const translations = form ? JSON.parse(form.dataset.aceLoginLabels) : null;
    const password = form?.querySelector('input[name="password"]');
    const toggleLabel = form?.querySelector('[data-ace-password-toggle]');

    function updatePasswordToggle() {
        if (toggleLabel && password) {
            toggleLabel.textContent = translations[form.lang][password.type === 'password' ? 'show' : 'hide'];
        }
    }

    function updateForm(language) {
        if (!form || form.lang === language) return;
        const labels = translations[language];
        form.lang = language;
        for (const node of form.querySelectorAll('[data-ace-text]')) {
            node.textContent = labels[node.dataset.aceText];
        }
        for (const input of form.querySelectorAll('[data-ace-placeholder]')) {
            input.placeholder = labels[input.dataset.acePlaceholder];
        }
        for (const node of form.querySelectorAll('[data-ace-title]')) {
            node.title = labels[node.dataset.aceTitle];
        }
        updatePasswordToggle();
    }

    // Joomla changes the input type when its native password toggle is clicked.
    if (password && toggleLabel) {
        new MutationObserver(updatePasswordToggle).observe(password, { attributes: true, attributeFilter: ['type'] });
    }

    const switcher = document.querySelector('.ace-nav .gptranslate_wrapper');
    if (!switcher) return;
    function updateLanguage() {
        const selected = switcher.querySelector('a.gpt-current[data-gpt-lang]');
        const language = selected?.dataset.gptLang.toLowerCase().split(/[-_]/)[0];
        if (language !== 'en' && language !== 'fr') return;
        for (const label of headerLabels) {
            if (label.lang === language) continue;
            label.lang = language;
            label.textContent = language === 'fr' ? label.dataset.aceLabelFr : label.dataset.aceLabelEn;
        }
        updateForm(language);
    }
    // GPTranslate can initialize late or change languages without a page load.
    new MutationObserver(updateLanguage).observe(switcher, {
        subtree: true, childList: true, attributes: true, attributeFilter: ['class', 'data-gpt-lang']
    });
    updateLanguage();
})();
