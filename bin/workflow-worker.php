#!/usr/bin/env php
<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/../app/bootstrap.php';
try{
    $oid=$argv[1]??null;
    if($oid!==null&&!preg_match('/^[a-f0-9]{32}$/D',$oid))throw new DomainException('Μη έγκυρο γραφείο.');
    echo json_encode(Talos\wfWorker($oid),JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'Workflow: '.$e->getMessage().PHP_EOL);exit(1);}
