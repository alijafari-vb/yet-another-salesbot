<?php

declare(strict_types=1);

$pdo->exec("INSERT INTO admin (id_admin,username,password,rule) VALUES
('9101','policyB','','administrator'),('9102','policyC','','ADMINISTRATOR')");
$primaryRules = '/api/checkout-draft.php?channel=primary&workspace=1';
$rule = ['route'=>'admin/rules','context'=>[]];
$ownerRule = ['route'=>'owner/localPolicy','context'=>[]];
$central = static fn (int $id, array $body, int $status=200) =>
    $request($primaryRules,$status,$body + $rule,[$proof($id)])['obj'] ?? [];
$central(9102,['phase'=>'read'],403);
$central(420001,['phase'=>'read'],403);
$request($bankUrl,403,['phase'=>'read']+$rule,$ownerProof);
check($central(9100,['phase'=>'read'])['inputs']['set3_card']['value']==='on','Default ceiling');
$previewRule = static fn (string $mode, string $revision, string $slot='n116') =>
    ['phase'=>'review','slot'=>$slot,'id'=>$revision,'context'=>[],'intent'=>'preview3',
        'reference'=>vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex(random_bytes(16)),4)),
        'values'=>['set3_card'=>$mode]];
$pendingRule = static fn (array $body, array $response) =>
    ['phase'=>'commit','reference'=>$body['reference'],'token'=>$response['token']];
$localState = $request($bankUrl,200,['phase'=>'read']+$ownerRule,$ownerProof)['obj'];
$localReview = $previewRule('off',$localState['actions']['n59']['id'],'n59');
$localCommit = $pendingRule($localReview,$request($bankUrl,200,$localReview+$ownerRule,$ownerProof)['obj']);
$offReview = $previewRule('off','0');
$expiredRule = $pendingRule($offReview,$central(9100,$offReview));
$pdo->exec('UPDATE checkout_reseller_card_review SET expires_at=UNIX_TIMESTAMP()');
$central(9100,$expiredRule,409);
$offCommit = $pendingRule($offReview,$central(9100,$offReview));
$central(9101,$offCommit,409);
$pdo->exec("UPDATE admin SET rule='support' WHERE id_admin='9100'");
$central(9100,$offCommit,403);
$pdo->exec("UPDATE admin SET rule='administrator' WHERE id_admin='9100'");
$central(9100,$offCommit,409);
$otherReview = $previewRule('off','0');
$otherCommit = $pendingRule($otherReview,$central(9101,$otherReview));
$browserAction('central-policy.cjs',[$base,substr($proof(9100),strlen('X-Telegram-Init-Data: '))]);
$central(9101,$otherCommit,409);
$request($bankUrl,409,$localCommit+$ownerRule,$ownerProof);
$blocked = $request($bankUrl,200,['phase'=>'read']+$ownerRule,$ownerProof)['obj'];
check($blocked['inputs']['set3_card']['disabled'] && $blocked['values']['t26']==='بسته','Central restriction');
$request($bankUrl,409,$localReview+$ownerRule,$ownerProof);
$counts = static fn () => $pdo->query('SELECT (SELECT COUNT(*) FROM checkout_seller_invoice),
    (SELECT COUNT(*) FROM checkout_seller_delivery), (SELECT COUNT(*) FROM checkout_seller_credit_hold),
    (SELECT reserved_toman FROM checkout_seller_credit WHERE tenant_id=22)')->fetch(PDO::FETCH_NUM);
$beforeBlock = $counts();
$request($sellerApi,409,['draftId'=>$afterChange['draftId']],$buyerProof);
check($counts()===$beforeBlock, 'Blocked invoice persisted');
check($request($sellerApi.'&invoiceId='.$renewInvoice,200,null,$buyerProof)['obj']['transferCard']===$priorInvoice['transferCard'],'Old destination changed');
$restore = $previewRule('on','1');
$restoreCommit = $pendingRule($restore,$central(9100,$restore));
$central(9100,$restoreCommit);
$central(9100,$restoreCommit);
$request($bankUrl,409,$localCommit+$ownerRule,$ownerProof);
check((int)$pdo->query('SELECT COUNT(*) FROM checkout_reseller_card_rule')->fetchColumn()===3,'Duplicate policy');
$pdo->exec("DELETE FROM admin WHERE id_admin IN ('9101','9102')");
echo "Central reseller policy passed: signed roles, expiry, replay, invalidation, rollback and old destination.\n";
$browserAction('policy-roundtrip.cjs',[$base,substr($proof(9100),strlen('X-Telegram-Init-Data: ')),
    substr($ownerProof[0],strlen('X-Telegram-Init-Data: '))]);
echo "Browser policy: 17 + 9 saved and restored, two tenants, inherited lock and reopening passed.\n";
