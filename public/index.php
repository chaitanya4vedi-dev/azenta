<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/core.php';
require dirname(__DIR__).'/app/notifications.php';
require dirname(__DIR__).'/app/releases.php';
require dirname(__DIR__).'/app/business.php';
require dirname(__DIR__).'/app/companies.php';
require dirname(__DIR__).'/app/imports.php';
require dirname(__DIR__).'/app/import-preview.php';
require dirname(__DIR__).'/app/tally-ingress.php';
require dirname(__DIR__).'/app/quotes.php';
require dirname(__DIR__).'/app/quote-document.php';
require dirname(__DIR__).'/app/invoice-document.php';
require dirname(__DIR__).'/app/business-ui.php';
require dirname(__DIR__).'/app/business-search.php';
require dirname(__DIR__).'/app/privacy.php';
require dirname(__DIR__).'/app/native.php';
require dirname(__DIR__).'/app/push.php';
require dirname(__DIR__).'/app/conference.php';
require dirname(__DIR__).'/app/people.php';
require dirname(__DIR__).'/app/reporting.php';
require dirname(__DIR__).'/app/chat.php';
require dirname(__DIR__).'/app/actions.php';
require dirname(__DIR__).'/app/ui.php';
require dirname(__DIR__).'/app/workspace.php';
$p=(string)($_GET['p']??'home'); $id=(int)($_GET['id']??0);
ob_start();
try {
    if ($p==='tally_sync') tallyIngress();
    if ($p==='tally_invoice_pdf') tallyInvoicePdfIngress();
    if ($p==='release_dispatch') androidReleaseDispatch();
    if ($_SERVER['REQUEST_METHOD']==='POST') action();
    if ($p==='android_download') androidDownloadResponse();
    if ($p==='join') {
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
    }
    if ($p==='health') { query('SELECT id,category FROM alerts LIMIT 1'); query('SELECT id FROM business_jobs LIMIT 1'); header('Content-Type: application/json'); echo '{"ok":true}'; exit; }
    $u=me();
    if ($p==='meeting_calendar') {
        if (!$u) { http_response_code(401); exit; }
        meetingCalendar($u,$id);
    }
    if ($p==='business_lookup') {
        if (!$u) { http_response_code(401); header('Content-Type: application/json'); echo '{}'; exit; }
        businessSearchApi($u);
    }
    if ($p==='tally_workstation') {
        if (!$u || $u['role']!=='Admin') { http_response_code(403); exit; }
        $bundle=dirname(__DIR__).'/bin/azenta-tally-workstation.zip';
        if (!is_readable($bundle)) { http_response_code(404); exit; }
        session_write_close();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="azenta-tally-workstation.zip"');
        header('Content-Length: '.filesize($bundle));
        readfile($bundle);
        exit;
    }
    if ($p==='api') nativeApi($u,(string)($_GET['view']??'home'),(int)($_GET['id']??0),(int)($_GET['peer']??0),(int)($_GET['after']??0),(int)($_GET['before']??0));
    if ($p==='mobile_tasks') {
        header('Content-Type: application/json');
        if (!$u) { http_response_code(401); echo '{}'; exit; }
        $tasks=rows('SELECT t.id,t.objective,t.title,t.due,t.status,o.title AS objective_title FROM tasks t JOIN objectives o ON o.id=t.objective WHERE o.org=? AND t.owner=? ORDER BY t.due,t.id',[$u['org'],$u['id']]);
        echo json_encode(['tasks'=>$tasks,'csrf'=>$_SESSION['csrf'],'today'=>indiaToday()],JSON_THROW_ON_ERROR); exit;
    }
    if ($p==='native') nativeFeed($u);
    if ($p==='business_revision') businessRevisionResponse($u,$id);
    if ($p==='conference_asset' && $u) {
        $asset=match((string)($_GET['name']??'')) {
            'sdk'=>__DIR__.'/conference-sdk.js',
            'client'=>__DIR__.'/conference.js',
            default=>null,
        };
        if (!$asset || !is_readable($asset)) { http_response_code(404); exit; }
        header('Content-Type: application/javascript; charset=utf-8');
        readfile($asset);
        exit;
    }
    if ($p==='file' && $u) download($u,$id);
    if ($p==='chat_file') chatDownload($u,$id);
    if ($p==='invoice_file') invoiceFileDownload($u,$id);
    if ($p==='invoice_preview') previewTallyInvoiceCopy($u,$id);
    if ($p==='invoice_shared_pdf') sharedInvoiceFile();
    if ($p==='messages') { if (!$u) { http_response_code(401); exit; } session_write_close(); chatMessages($u,$id,(int)($_GET['after']??0),0,isset($_GET['after'])); exit; }
    if ($p==='quote_logo' && $u) quoteLogo(businessQuoteRecord($u,$id));
    if ($p==='import_template' && $u) downloadImportTemplate($u);
    if (in_array($p,['quote_share','quote_shared_logo','quote_shared_pdf','quote_shared_stamp'],true)) {
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        $key=$_GET['key']??null;
        $share=quoteShareRecord($key);
        if ($share && $p==='quote_shared_logo') quoteLogo($share);
        if (!$share) {
            http_response_code(404);
            if ($p!=='quote_share') exit;
            echo '<main class="legal-page">'; brand(); intro('Azenta','Quotation unavailable','Ask the sender for a current quotation link.'); echo '</main>';
        } elseif ($p==='quote_shared_pdf') businessQuotePdf($share);
        elseif ($p==='quote_shared_stamp') quoteStamp($share);
        else businessQuoteDocument($share,null,$key);
    }
    elseif ($p==='quote_pdf') {
        if (!$u) { http_response_code(401); exit; }
        businessQuotePdf(businessQuoteRecord($u,$id));
    }
    elseif ($p==='quote_stamp') {
        if (!$u) { http_response_code(404); exit; }
        quoteStamp(businessQuoteRecord($u,$id));
    }
    elseif ($p==='quote_document' && $u) businessQuoteDocument(businessQuoteRecord($u,$id),$u);
    else {
        if ($u) navShell($u,$p);
        if (isset($_SESSION['notice'])) { echo '<p class="notice" role="status">'.h($_SESSION['notice']).'</p>'; unset($_SESSION['notice']); }
        if (isset($_SESSION['secret'])) { $secret=$_SESSION['secret']; unset($_SESSION['secret']); echo '<section class="notice"><strong>Save this now</strong><p>'.h($secret).'</p></section>'; }
        if (!$u) {
            if ($p==='privacy') privacyPage(null);
            elseif ($p==='app_update') {
                echo '<main class="content">';
                brand();
                intro('Android','Azenta application update');
                androidDownload(true);
                echo '</main>';
            } else authPage($p);
        }
        else {
            if ($u['expires']<indiaToday()) echo '<p class="notice">License expired. Workspace records are read-only.</p>';
            if ($p==='home'||$p==='objectives') overview($u,$p==='home');
            elseif ($p==='objective') objectivePage($u,$id);
            elseif ($p==='tasks') workspaceTasksPage($u);
            elseif ($p==='business_search') businessSearchPage($u);
            elseif ($p==='task_discussion') taskDiscussionPage($u,$id);
            elseif ($p==='conference') conferencePage($u,$id);
            elseif ($p==='business') businessWorkPage($u);
            elseif ($p==='bills'||$p==='quotes') businessList($u,$p==='bills'?'bill':'quote');
            elseif ($p==='quote_create') directQuotationPage($u);
            elseif ($p==='bill'||$p==='quote') businessDetail($u,$id,$p);
            elseif ($p==='catalog'||$p==='catalog_item') businessCatalogPage($u,$p==='catalog_item'?$id:0);
            elseif ($p==='imports') businessImportsPage($u);
        elseif ($p==='companies') companySettingsPage($u);
            elseif ($p==='privacy') privacyPage($u);
            elseif ($p==='privacy_cases'||$p==='privacy_queue') privacyCasesPage($u,$p==='privacy_queue');
            elseif ($p==='privacy_case') privacyCasePage($u,$id);
            elseif ($p==='notifications') notificationPage($u);
            elseif ($p==='employee_profile') employeeProfilePage($u);
            elseif ($p==='operations') operationsPage($u);
            elseif ($p==='app_update') { intro('Android','Azenta application update'); androidDownload(true); }
            else workspacePage($u,$p);
            echo '</main></div>';
        }
    }
} catch(Throwable $e) {
    ob_clean(); $expected=$e instanceof InputError;
    http_response_code($expected?422:503);
    if (!$expected) {
        error_log('Azenta request failure: '.get_class($e).' '.$e->getCode());
        try {
            operationalIncident('Workspace application error',get_class($e).'|'.$e->getCode());
            register_shutdown_function('dispatchAfterResponse',0);
        } catch (Throwable $loggingError) {
            error_log('Azenta incident storage unavailable: '.get_class($loggingError));
        }
    }
    if (($_SERVER['HTTP_ACCEPT']??'')==='application/json' || in_array($p,['api','native','business_revision','tally_sync','tally_invoice_pdf','business_lookup'],true)) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error'=>$expected?$e->getMessage():'The service could not complete this request. Try again.']);
        exit;
    }
    $embedded=androidBusinessView();
    echo '<main class="errorpage'.($embedded?' embedded':'').'">';
    if (!$embedded) brand();
    intro('Workspace',$expected?'Check your request':'Workspace temporarily unavailable',$expected?$e->getMessage():'The service could not complete this request. Try again or contact the administrator.');
    echo '<a href="/">Return to workspace</a></main>';
}
$body=ob_get_clean();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#153833"><title>Azenta · Team workspace</title><link rel="icon" href="/mark.svg" type="image/svg+xml"><link rel="preload" href="/fonts/Manrope.ttf" as="font" type="font/ttf" crossorigin><link rel="stylesheet" href="/workspace.css?v=<?= filemtime(__DIR__.'/workspace.css') ?>"><script defer src="/live.js?v=<?= filemtime(__DIR__.'/live.js') ?>"></script></head><body><?= $body ?></body></html>

