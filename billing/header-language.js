'use strict';

for (const label of document.querySelectorAll('.ace-nav [data-ace-label-en][data-ace-label-fr]')) {
    const switcher = label.closest('nav').querySelector('.gptranslate_wrapper');
    if (!switcher) continue;

    function updateLabel() {
        const selected = switcher.querySelector('a.gpt-current[data-gpt-lang]');
        const language = selected?.dataset.gptLang.toLowerCase().split(/[-_]/)[0];
        if ((language !== 'en' && language !== 'fr') || label.lang === language) return;
        label.lang = language;
        label.textContent = language === 'fr' ? label.dataset.aceLabelFr : label.dataset.aceLabelEn;
    }

    // The switcher can initialize late or change languages without a page load.
    new MutationObserver(updateLabel).observe(switcher, {
        subtree: true, childList: true, attributes: true, attributeFilter: ['class', 'data-gpt-lang']
    });
    updateLabel();
}
