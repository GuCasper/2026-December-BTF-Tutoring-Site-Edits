<?php
declare(strict_types=1);
// Run once after deployment to copy already attributed legacy records into player folders.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../minibridge-play-store.php';
$root=__DIR__.'/../minibridge-play-records';$count=0;
if(is_dir($root)&&file_put_contents($root.'/.htaccess',"Require all denied\n",LOCK_EX)===false)throw new RuntimeException('Cannot protect play archive');
foreach(minibridgePlayRecordFiles($root) as $file){
  $content=file_get_contents($file->getPathname());
  if($content===false)throw new RuntimeException('Cannot read archive');
  if(!minibridgeRecordPlayerCodes(minibridgeRecordTags($content)))continue;
  $relative=str_replace('\\','/',substr($file->getPathname(),strlen($root)+1));
  minibridgeSavePlayerCopies($root,$relative,$content);$count++;
}
echo "Backfilled $count attributed boards. Existing archives were retained.\n";
