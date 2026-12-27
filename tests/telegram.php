<?php
require __DIR__.'/bootstrap.php';
use Hobotix\Lightbot\TelegramClient;
$message=['rich'=>'<h2>Test</h2>','basic'=>'<b>Test</b>'];
test('rich transport sends structured payload with parsed success',function()use($message){
 $seen=[];$client=new TelegramClient(function($method,$token,$payload)use(&$seen){$seen=[$method,$payload];return ['http'=>200,'body'=>['ok'=>true,'result'=>['message_id'=>42]],'error'=>false];});
 $r=$client->send('fake','-123',$message);eq($r['status'],'sent');eq($seen[0],'sendRichMessage');eq($seen[1]['rich_message'],['html'=>'<h2>Test</h2>']);
});
test('explicit unsupported rich format falls back once',function()use($message){
 $methods=[];$c=new TelegramClient(function($method,$token,$payload)use(&$methods){$methods[]=$method;return $method==='sendRichMessage'?['http'=>400,'body'=>['ok'=>false,'error_code'=>400,'description'=>'Bad Request: rich messages are not supported in this chat'],'error'=>false]:['http'=>200,'body'=>['ok'=>true,'result'=>['message_id'=>43]],'error'=>false];});
 eq($c->send('fake','-123',$message)['status'],'sent');eq($methods,['sendRichMessage','sendMessage']);
});
test('timeout malformed response and server failure never duplicate via fallback',function()use($message){
 foreach([['http'=>0,'body'=>null,'error'=>true],['http'=>200,'body'=>null,'error'=>false],['http'=>502,'body'=>null,'error'=>false]] as $response){$n=0;$c=new TelegramClient(function()use($response,&$n){$n++;return $response;});eq($c->send('fake','-123',$message)['status'],'uncertain');eq($n,1);}
});
test('API rejection preserves retry-after and never leaks description or token',function()use($message){
 $n=0;$c=new TelegramClient(function()use(&$n){$n++;return ['http'=>429,'body'=>['ok'=>false,'error_code'=>429,'description'=>'secret-token','parameters'=>['retry_after'=>600]],'error'=>false];});
 $r=$c->send('fake','-123',$message);eq($r['status'],'rejected');eq($r['retry_after'],600);eq($n,1);eq(str_contains(json_encode($r),'secret-token'),false);
});
test('unauthorized and unrelated bad requests do not fall back',function()use($message){
 foreach([401,403,400] as $code){$n=0;$c=new TelegramClient(function()use($code,&$n){$n++;return ['http'=>$code,'body'=>['ok'=>false,'error_code'=>$code,'description'=>'Bad Request: chat not found'],'error'=>false];});eq($c->send('fake','-123',$message)['status'],'rejected');eq($n,1);}
});
test('DTEK composer buttons survive native rich and basic fallback transports',function(){
 $composer=new Hobotix\Lightbot\MessageComposer();$config=['dtek'=>['region'=>'kyiv-region','group'=>'GPV5.2']];$snapshot=Hobotix\Lightbot\ScheduleCache::unavailable();$now=at('2026-11-10 09:00');
 $messages=[$composer->event('light.hobotix.dev',$config,true,1,0,$snapshot,$now),$composer->digest('light.hobotix.dev',$config,$snapshot,$now),$composer->verification('light.hobotix.dev',$config,$snapshot,$now)];
 foreach($messages as $message){$seen=[];$client=new TelegramClient(function($method,$token,$payload)use(&$seen){$seen[]=$payload;return $method==='sendRichMessage'?['http'=>400,'error'=>false,'body'=>['ok'=>false,'description'=>'rich messages are not supported']]:['http'=>200,'error'=>false,'body'=>['ok'=>true,'result'=>['message_id'=>3]]];});
  $client->send('fake','-1',$message);foreach($seen as $payload)eq($payload['reply_markup']['inline_keyboard'][0][0]['callback_data']??null,'dtek:refresh');
 }
});
test('rich edits target the original post and preserve its refresh button',function()use($message){
 $seen=[];$client=new TelegramClient(function($method,$token,$payload)use(&$seen){$seen[]=[$method,$payload];return ['http'=>200,'error'=>false,'body'=>['ok'=>true,'result'=>['message_id'=>42]]];});
 $markup=['inline_keyboard'=>[[['text'=>'Refresh','callback_data'=>'dtek:refresh']]]];
 $result=$client->edit('fake','-123',42,$message+['reply_markup'=>$markup]);
 eq($result['status'],'sent');eq($result['format'],'rich');eq(count($seen),1);
 eq($seen[0][0],'editMessageText');eq($seen[0][1]['message_id'],42);eq($seen[0][1]['chat_id'],'-123');
 eq($seen[0][1]['rich_message'],['html'=>'<h2>Test</h2>']);eq($seen[0][1]['reply_markup'],$markup);
});
test('basic posts retain HTML text format when edited',function()use($message){
 $seen=[];$client=new TelegramClient(function($method,$token,$payload)use(&$seen){$seen=[$method,$payload];return ['http'=>200,'error'=>false,'body'=>['ok'=>true,'result'=>['message_id'=>42]]];});
 eq($client->edit('fake','-123',42,$message,'basic')['status'],'sent');
 eq($seen[0],'editMessageText');eq($seen[1]['text'],'<b>Test</b>');eq($seen[1]['parse_mode'],'HTML');eq(isset($seen[1]['rich_message']),false);
});
test('not modified edits count as successful idempotent delivery',function()use($message){
 $count=0;$client=new TelegramClient(function()use(&$count){$count++;return ['http'=>400,'error'=>false,'body'=>['ok'=>false,'error_code'=>400,'description'=>'Bad Request: message is not modified: specified new message content is exactly the same']];});
 $result=$client->edit('fake','-123',42,$message);eq($result['status'],'sent');eq($result['code'],'not_modified');eq($count,1);
});
test('unsupported rich edit falls back on the same message without sending a replacement',function()use($message){
 $seen=[];$client=new TelegramClient(function($method,$token,$payload)use(&$seen){$seen[]=[$method,$payload];return isset($payload['rich_message'])?['http'=>400,'error'=>false,'body'=>['ok'=>false,'error_code'=>400,'description'=>'Rich messages are not supported']]:['http'=>200,'error'=>false,'body'=>['ok'=>true,'result'=>['message_id'=>42]]];});
 $result=$client->edit('fake','-123',42,$message);eq($result['status'],'sent');eq($result['format'],'basic');eq(count($seen),2);
 foreach($seen as [$method,$payload]){eq($method,'editMessageText');eq($payload['message_id'],42);}
});
test('edit failures never send replacement messages or leak API descriptions',function()use($message){
 foreach([
  ['http'=>0,'error'=>true,'body'=>null],['http'=>502,'error'=>false,'body'=>null],
  ['http'=>200,'error'=>false,'body'=>['ok'=>true,'result'=>['message_id'=>99]]],
  ['http'=>403,'error'=>false,'body'=>['ok'=>false,'error_code'=>403,'description'=>'private token']],
  ['http'=>429,'error'=>false,'body'=>['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>900]]],
  ['http'=>400,'error'=>false,'body'=>['ok'=>false,'error_code'=>400,'description'=>'Bad Request: message to edit not found']],
 ] as $response){
  $seen=[];$client=new TelegramClient(function($method)use(&$seen,$response){$seen[]=$method;return $response;});
  $result=$client->edit('fake','-123',42,$message);eq($seen,['editMessageText']);eq($result['status'],$response['http']>=400&&$response['http']<500?'rejected':'uncertain');
  eq(str_contains(json_encode($result),'private token'),false);
  if($response['http']===429)eq($result['retry_after'],900);
 }
});
test('invalid edit targets cannot issue Telegram requests',function()use($message){
 $count=0;$client=new TelegramClient(function()use(&$count){$count++;throw new RuntimeException('unexpected');});
 foreach([['','-1',1,'rich'],['fake','',1,'rich'],['fake','-1',0,'rich'],['fake','-1',1,'invalid']] as [$token,$chat,$id,$format])eq($client->edit($token,$chat,$id,$message,$format)['status'],'rejected');
 eq($count,0);
});
