<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/Remote.php';require __DIR__.'/s3_endpoint.php';
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);echo "PASS $label\n";}
$h=m123Transport($argv[1]);$k=$argv[1].'/objects/'.hash('sha256','probe');
ck($h->request('GET',$k)->status===404,'missing key');
$a=$h->request('PUT',$k,['if-none-match'=>'*'],'first');ck($a->status===200,'create');$tag=$a->etag();
ck($h->request('PUT',$k,['if-none-match'=>'*'],'duplicate')->status===412,'duplicate create refused');
$b=$h->request('PUT',$k,['if-match'=>$tag],'second');ck($b->status===200,'replace');$new=$b->etag();ck($new!==$tag,'distinct ETag');
ck($h->request('PUT',$k,['if-match'=>$tag],'stale')->status===412,'stale update refused');
ck($h->conditionalObjectDelete($k,$tag)->status===412,'stale delete refused');ck($h->request('GET',$k)->body==='second','stale delete preserved object');
ck($h->conditionalObjectDelete($k,$new)->status===204,'valid delete');ck($h->request('GET',$k)->status===404,'deleted object absent');
