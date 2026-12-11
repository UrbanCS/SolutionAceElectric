<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__).'/billing/core.php';
require_once dirname(__DIR__).'/billing/workspace.php';
$sandbox = true;
$config = [];

function formToken(): string { return ''; }
function checkCatalog(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
    echo "PASS $test\n";
}

$customers = [];
for ($id = 1; $id <= 1005; $id++) {
    $customers[$id] = ['Id'=>(string)$id, 'DisplayName'=>'Client '.$id];
}
$customers[1006] = ['Id'=>'1006','DisplayName'=>'Électricité & fils','CompanyName'=>'Atelier du Nord',
    'GivenName'=>'Gaétan','FamilyName'=>'Témoin','Active'=>false];
foreach (['' => 1006, 'electricite' => 1, 'du nord' => 1, 'gaetan temoin' => 1, 'absent xyz' => 0] as $query => $expected) {
    $_GET['q'] = $query;
    ob_start();
    clientDirectory($customers, true);
    $html = ob_get_clean();
    checkCatalog(substr_count($html, '<li>') === $expected, 'directory search: '.($query ?: 'full list'));
    if ($expected) checkCatalog(str_contains($html,'Électricité &amp; fils (inactive)'), 'escaped inactive match beyond row 1000');
    else checkCatalog(str_contains($html,'No clients found.'), 'empty search results');
}

$items = [
    ['Id'=>'1','Name'=>'Zoom','Type'=>'Service','Active'=>true],
    ['Id'=>'2','FullyQualifiedName'=>'Éclairage 10','Type'=>'Inventory','Active'=>true],
    ['Id'=>'3','FullyQualifiedName'=>'Éclairage 2','Type'=>'NonInventory','Active'=>true],
];
$job = ['id'=>'fixture','note'=>'','customer'=>'1006','revision'=>0,'lines'=>[]];
ob_start();
documentForm('Invoice','',$items,array_reverse($customers,true),$job,[]);
$html = ob_get_clean();
$two = strpos($html, '>Client 2</option>');
$ten = strpos($html, '>Client 10</option>');
checkCatalog($two !== false && $ten !== false && $two < $ten, 'natural client order');
checkCatalog(str_contains($html,'value="1006" selected>Électricité &amp; fils'), 'saved customer selection preserved');
preg_match_all('/data-name="([^"]+)"/', $html, $matches);
checkCatalog($matches[1] === ['Éclairage 2','Éclairage 10','Zoom'], 'materials and services sorted by visible name');
