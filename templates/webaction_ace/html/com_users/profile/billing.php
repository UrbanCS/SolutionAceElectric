<?php
defined('_JEXEC') or die;

// Joomla has authenticated the site user and applied its session and MFA checks.
$app = \Joomla\CMS\Factory::getApplication();
$identity = $app->getIdentity();
require JPATH_ROOT.'/billing/client-view.php';
clientInvoices($identity);
$app->close();
