<?php
defined('_JEXEC') or die;
class SppagebuilderAddonaceheader extends SppagebuilderAddons
{
    public function render()
    {
        $v = $this->addon->settings;
        $esc = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
        $link = static fn($url) => preg_match('~^(?:https?://|/(?!/)|#)~i', (string)$url) ? $url : '';
        $logo = is_object($v->logo ?? null) ? $v->logo->src : ($v->logo ?? '/templates/webaction_ace/assets/logo-header.png');
        if ($logo && !preg_match('~^(?:https?://|/)~i', $logo)) $logo = '/'.ltrim($logo, '/');
        $phone = $v->phone ?? '613-636-0536';
        $digits = preg_replace('/\D/', '', $phone);
        $tel = 'tel:+'.(strlen($digits) === 10 ? '1' : '').$digits;
        $mail = $v->email ?? 'info@aceelectric.ca';
        $app = \Joomla\CMS\Factory::getApplication();
        $signedIn = $app->isClient('site') && !empty($app->getIdentity()->id);
        $ctaUrl = $link($v->quote_url ?? '/index.php/client-zone');
        $englishLabel = $v->quote ?? 'CLIENT ZONE';
        $frenchLabel = strcasecmp(trim($englishLabel), 'Client Zone') === 0 ? 'Espace client' : null;
        if ($signedIn) {
            $ctaUrl = '/billing/';
            $englishLabel = 'Billing';
            $frenchLabel = 'Facturation';
        }
        // GPTranslate also allows a French page to be opened directly.
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $language = preg_match('~^/(?:index\.php/)?fr(?:[-_]ca)?(?:/|$)~i', (string)$path) ? 'fr' : 'en';
        $schema=['@context'=>'https://schema.org','@type'=>'Electrician','name'=>'Ace Electric Inc.','telephone'=>$phone,'email'=>$mail,'url'=>\Joomla\CMS\Uri\Uri::root(),'address'=>['@type'=>'PostalAddress','streetAddress'=>'235 Kitchener Street','addressLocality'=>'Hawkesbury','addressRegion'=>'ON','postalCode'=>'K6A 2P1','addressCountry'=>'CA']];
        ob_start();
?>
<header role="banner" class="ace-header"><a class="brand" href="/"><img src="<?= $esc($logo) ?>" alt="<?= $esc($v->alt ?? 'Ace Electric Inc. — Home') ?>"></a>
<div class="topline"><a href="/index.php/contact"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.3" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></svg> <?= $esc($v->location ?? 'Hawkesbury, Ontario') ?></a><a href="<?= $esc($tel) ?>"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.3" aria-hidden="true"><path fill="currentColor" stroke="none" d="M5 2 2 5c0 8 9 17 17 17l3-3-5-5-3 2c-3-1-5-3-6-6l2-3z"/></svg> <?= $esc($phone) ?></a><a href="mailto:<?= $esc($mail) ?>"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.3" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="m3 6 9 7 9-7"/></svg> <?= $esc($mail) ?></a></div>
<button type="button" class="menu-toggle" aria-controls="navigation" aria-expanded="false">☰ Menu</button>
<nav class="ace-nav" id="navigation" aria-label="Main navigation"><?php foreach (\Joomla\CMS\Helper\ModuleHelper::getModules('ace-menu') as $module) echo \Joomla\CMS\Helper\ModuleHelper::renderModule($module, ['style'=>'none']); ?>
<a class="quote<?= $frenchLabel !== null ? ' notranslate' : '' ?>" href="<?= $esc($ctaUrl) ?>"<?= $frenchLabel !== null ? ' translate="no"' : '' ?>>
    ✉ &nbsp;<?php if ($frenchLabel !== null): ?>
        <span data-ace-label-en="<?= $esc($englishLabel) ?>" data-ace-label-fr="<?= $esc($frenchLabel) ?>" lang="<?= $language ?>"><?= $esc($language === 'fr' ? $frenchLabel : $englishLabel) ?></span>
    <?php else: ?>
        <?= $esc($englishLabel) ?>
    <?php endif; ?> ❯
</a></nav></header>
<?php if ($frenchLabel !== null): ?>
<script defer src="/billing/header-language.js?v=2"></script>
<?php endif; ?>
<?php if ($app->input->getCmd('view') !== 'form'): ?>
<script type="application/ld+json"><?= json_encode($schema, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES) ?></script>
<?php endif; ?>
<?php
        return ob_get_clean();
    }
}
