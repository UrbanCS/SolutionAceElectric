<?php

/**
 * @package     Joomla.Site
 * @subpackage  mod_login
 *
 * @copyright   (C) 2006 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Router\Route;

// Other login modules continue to use Joomla's installed layout.
if ((int) $module->id !== 115) {
    require JPATH_ROOT . '/modules/mod_login/tmpl/default.php';
    return;
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$language = preg_match('~^/(?:index\.php/)?fr(?:[-_]ca)?(?:/|$)~i', (string) $path) ? 'fr' : 'en';
$labels = [
    'en' => [
        'username' => 'Username', 'password' => 'Password',
        'show' => 'Show password', 'hide' => 'Hide password',
        'remember' => 'Remember me', 'submit' => 'Sign in',
        'invoices' => 'View my invoices without an account',
        'reset' => 'Forgot your password?', 'remind' => 'Forgot your username?',
        'register' => 'Create an account',
    ],
    'fr' => [
        'username' => 'Identifiant', 'password' => 'Mot de passe',
        'show' => 'Afficher le mot de passe', 'hide' => 'Masquer le mot de passe',
        'remember' => 'Rester connecté', 'submit' => 'Se connecter',
        'invoices' => 'Consulter mes factures sans compte',
        'reset' => 'Mot de passe oublié ?', 'remind' => 'Identifiant oublié ?',
        'register' => 'Créer un compte',
    ],
];
$label = static fn(string $key): string => htmlspecialchars($labels[$language][$key], ENT_QUOTES, 'UTF-8');

$app->getDocument()->getWebAssetManager()
    ->useScript('core')
    ->useScript('keepalive')
    ->useScript('field.passwordview');

Text::script('JSHOWPASSWORD');
Text::script('JHIDEPASSWORD');
?>
<form id="login-form-<?php echo $module->id; ?>" class="mod-login notranslate" translate="no" lang="<?= $language ?>"
    data-ace-login-labels="<?= htmlspecialchars(json_encode($labels, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
    action="<?php echo Route::_('index.php', true); ?>" method="post">

    <?php if ($params->get('pretext')) : ?>
        <div class="mod-login__pretext pretext">
            <p><?php echo $params->get('pretext'); ?></p>
        </div>
    <?php endif; ?>

    <div class="mod-login__userdata userdata">
        <div class="mod-login__username form-group">
            <?php if (!$params->get('usetext', 0)) : ?>
                <div class="input-group">
                    <input id="modlgn-username-<?php echo $module->id; ?>" type="text" name="username" class="form-control" autocomplete="username" data-ace-placeholder="username" placeholder="<?= $label('username') ?>">
                    <label for="modlgn-username-<?php echo $module->id; ?>" class="visually-hidden" data-ace-text="username"><?= $label('username') ?></label>
                    <span class="input-group-text" data-ace-title="username" title="<?= $label('username') ?>">
                        <span class="icon-user icon-fw" aria-hidden="true"></span>
                    </span>
                </div>
            <?php else : ?>
                <label for="modlgn-username-<?php echo $module->id; ?>" data-ace-text="username"><?= $label('username') ?></label>
                <input id="modlgn-username-<?php echo $module->id; ?>" type="text" name="username" class="form-control" autocomplete="username" data-ace-placeholder="username" placeholder="<?= $label('username') ?>">
            <?php endif; ?>
        </div>

        <div class="mod-login__password form-group">
            <?php if (!$params->get('usetext', 0)) : ?>
                <div class="input-group">
                    <input id="modlgn-passwd-<?php echo $module->id; ?>" type="password" name="password" autocomplete="current-password" class="form-control" data-ace-placeholder="password" placeholder="<?= $label('password') ?>">
                    <label for="modlgn-passwd-<?php echo $module->id; ?>" class="visually-hidden" data-ace-text="password"><?= $label('password') ?></label>
                    <button type="button" class="btn btn-secondary input-password-toggle">
                        <span class="icon-eye icon-fw" aria-hidden="true"></span>
                        <span class="visually-hidden" data-ace-password-toggle><?= $label('show') ?></span>
                    </button>
                </div>
            <?php else : ?>
                <label for="modlgn-passwd-<?php echo $module->id; ?>" data-ace-text="password"><?= $label('password') ?></label>
                <div class="input-group">
                    <input id="modlgn-passwd-<?php echo $module->id; ?>" type="password" name="password" autocomplete="current-password" class="form-control" data-ace-placeholder="password" placeholder="<?= $label('password') ?>">
                    <button type="button" class="btn btn-secondary input-password-toggle">
                        <span class="icon-eye icon-fw" aria-hidden="true"></span>
                        <span class="visually-hidden" data-ace-password-toggle><?= $label('show') ?></span>
                    </button>
                </div>
            <?php endif; ?>
        </div>

        <?php if (PluginHelper::isEnabled('system', 'remember')) : ?>
            <div class="mod-login__remember form-group">
                <div id="form-login-remember-<?php echo $module->id; ?>" class="form-check">
                    <input type="checkbox" name="remember" class="form-check-input" value="yes" id="form-login-input-remember-<?php echo $module->id; ?>">
                    <label data-ace-text="remember" class="form-check-label" for="form-login-input-remember-<?php echo $module->id; ?>">
                        <?= $label('remember') ?>
                    </label>
                </div>
            </div>
        <?php endif; ?>

        <?php foreach ($extraButtons as $button) :
            $dataAttributeKeys = array_filter(array_keys($button), function ($key) {
                return substr($key, 0, 5) == 'data-';
            });
            ?>
            <div class="mod-login__submit form-group">
                <button type="button"
                        class="btn btn-secondary w-100 <?php echo $button['class'] ?? '' ?>"
                        <?php foreach ($dataAttributeKeys as $key) : ?>
                            <?php echo $key ?>="<?php echo $button[$key] ?>"
                        <?php endforeach; ?>
                        <?php if ($button['onclick']) : ?>
                        onclick="<?php echo $button['onclick'] ?>"
                        <?php endif; ?>
                        title="<?php echo Text::_($button['label']) ?>"
                        id="<?php echo $button['id'] ?>"
                        >
                    <?php if (!empty($button['icon'])) : ?>
                        <span class="<?php echo $button['icon'] ?>"></span>
                    <?php elseif (!empty($button['image'])) : ?>
                        <?php echo $button['image']; ?>
                    <?php elseif (!empty($button['svg'])) : ?>
                        <?php echo $button['svg']; ?>
                    <?php endif; ?>
                    <?php echo Text::_($button['label']) ?>
                </button>
            </div>
        <?php endforeach; ?>

        <div class="mod-login__submit form-group">
            <button data-ace-text="submit" type="submit" name="Submit" class="btn btn-primary w-100"><?= $label('submit') ?></button>
        </div>

        <?php
            $usersConfig = ComponentHelper::getParams('com_users'); ?>
            <ul class="mod-login__options list-unstyled">
                <li><a data-ace-text="invoices" href="/billing/invoices.php"><?= $label('invoices') ?></a></li>
                <?php if ($params->get('showPasswordReset', 1)) : ?>
                <li>
                    <a data-ace-text="reset" href="<?php echo Route::_('index.php?option=com_users&view=reset'); ?>">
                    <?= $label('reset') ?></a>
                </li>
                <?php endif; ?>
                <?php if ($params->get('showUsernameReminder', 1)) : ?>
                <li>
                    <a data-ace-text="remind" href="<?php echo Route::_('index.php?option=com_users&view=remind'); ?>">
                    <?= $label('remind') ?></a>
                </li>
                <?php endif; ?>
                <?php if ($usersConfig->get('allowUserRegistration')) : ?>
                <li>
                    <a href="<?php echo Route::_($registerLink); ?>">
                    <span data-ace-text="register"><?= $label('register') ?></span> <span class="icon-register" aria-hidden="true"></span></a>
                </li>
                <?php endif; ?>
            </ul>
        <input type="hidden" name="option" value="com_users">
        <input type="hidden" name="task" value="user.login">
        <input type="hidden" name="return" value="<?php echo $return; ?>">
        <?php echo HTMLHelper::_('form.token'); ?>
    </div>
    <?php if ($params->get('posttext')) : ?>
        <div class="mod-login__posttext posttext">
            <p><?php echo $params->get('posttext'); ?></p>
        </div>
    <?php endif; ?>
</form>
