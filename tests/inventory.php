<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/automation-pause.php';
require dirname(__DIR__).'/src/fleet-store.php';
require dirname(__DIR__).'/src/server-inventory.php';

function inventoryCheck(bool $ok,string $description): void
{
    if (!$ok) { throw new RuntimeException($description); }
    echo 'PASS '.$description.PHP_EOL;
}

function inventoryRejects(callable $run): bool
{
    try { $run(); }
    catch (FleetError) { return true; }
    return false;
}

$keyType='ssh-ed25519';
$blob=pack('N',strlen($keyType)).$keyType.pack('N',32).str_repeat('a',32);
$public=$keyType.' '.base64_encode($blob);
$raw="monitor-bot-inventory-v1\neth0\n101.00 100 40 2000 1000 0 10 4096 2048 1 1\n"
    ."102.00 200 80 3500 2000 10 12 4096 1024 1 1";
$metric=InventorySsh::metrics($raw);
inventoryCheck($metric['cpu']===60.0 && $metric['ram']===75.0 && $metric['rx']===1500.0
    && $metric['tx']===1000.0 && $metric['read']===5120.0 && $metric['write']===1024.0,'CPU, RAM and interval rates');
inventoryCheck(inventoryRejects(fn()=>InventorySsh::metrics(str_replace('102.00','101.00',$raw))),'invalid sampling interval rejected');
inventoryCheck(InventorySsh::hostKey($public)['fingerprint']==='SHA256:'.rtrim(base64_encode(hash('sha256',$blob,true)),'='),
    'host fingerprint uses the OpenSSH key blob');
inventoryCheck(inventoryRejects(fn()=>InventorySsh::hostKey($public."\nnot-a-host-key")),'host key injection rejected');
inventoryCheck(inventoryRejects(fn()=>ServerInventory::host(['ip'=>'127.0.0.1','name'=>'loopback','user'=>'root'])),
    'loopback cannot be enrolled');
inventoryCheck(ServerInventory::host(['ip'=>'2001:0db8::45','name'=>'IPv6 test','user'=>'test','port'=>'2222'])['ip']==='2001:db8::45',
    'IPv6 address and non-default SSH port accepted');

class InventoryFixture extends InventorySsh
{
    public string $public='';
    public array $calls=[];

    public function inspect(array $host): array { $this->calls[]='inspect'; return self::hostKey($this->public); }
    public function createKey(string $id): string { $this->calls[]='key'; return $this->public; }
    public function provision(array $host,string $password,string $public): void { $this->calls[]='setup'; }
    public function forgetKey(string $id): void { $this->calls[]='delete'; }
    public function samples(array $hosts): array {
        $this->calls[]='sample';
        return array_fill_keys(array_column($hosts,'id'),['cpu'=>60,'at'=>time()]);
    }
}

$dir=sys_get_temp_dir().'/inventory-tests-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
file_put_contents($dir.'/fleet.key',random_bytes(32));
$db=new FleetStore(['data_dir'=>$dir,'fleet_key'=>$dir.'/fleet.key']);
$fixture=new InventoryFixture($dir);
$fixture->public=$public;
$panel=new ServerInventory($db,$fixture);
$request=['name'=>'Example','ip'=>'192.0.2.9','port'=>'2244','user'=>'test'];
$proof=$panel->run('inventory-inspect',$request,'fixture');
$enroll=$request+['hostKey'=>$proof['key'],'fingerprint'=>$proof['fingerprint'],'password'=>'example-not-stored'];
inventoryCheck(inventoryRejects(fn()=>$panel->run('inventory-enroll',$enroll,'fixture')) && $fixture->calls===['inspect'],
    'unconfirmed host fingerprint cannot trigger authentication');
$result=$panel->run('inventory-enroll',$enroll+['confirmed'=>true],'fixture');
$id=$result['host']['id'];
$rows=$db->sql('SELECT * FROM inventory_hosts')->fetchAll();
inventoryCheck($fixture->calls===['inspect','key','setup','sample'] && !str_contains(json_encode($rows),'example-not-stored'),
    'registration validates restricted sampling and never stores password');
$list=$panel->run('inventory-list',[],'fixture');
inventoryCheck($list['hosts']===[array_diff_key($rows[0],['host_key'=>true])+['panel'=>1]] && count($fixture->calls)===4,
    'listing hosts makes no SSH calls and returns no host key');
$panel->run('inventory-sample',['ids'=>[$id]],'fixture');
inventoryCheck(end($fixture->calls)==='sample','on-demand sample invokes SSH');
$other=$panel->run('inventory-enroll',array_replace($enroll,['ip'=>'192.0.2.10','confirmed'=>true]),'fixture')['host']['id'];
$pause=new AutomationPause($dir);
$pause->setPaused(true);
$panel->collectDue(time());
inventoryCheck($db->sql("SELECT cpu FROM server_samples WHERE target=?",['ssh:'.$other])->fetchColumn()==60,
    'background read-only SSH sampler records history during an automation pause');
$pause->setPaused(false);
$bytes=count($fixture->calls);
$panel->run('inventory-move',['id'=>$other,'panel'=>2],'fixture');
$ordered=$panel->run('inventory-move',['id'=>$id,'panel'=>2,'before'=>$other],'fixture')['hosts'];
inventoryCheck(array_column($ordered,'id')===[$id,$other] && array_column($ordered,'panel')===[2,2]
    && count($fixture->calls)===$bytes,'panel grouping and order are saved without SSH');
$panel->run('inventory-remove',['id'=>$other],'fixture');
$panel->run('inventory-remove',['id'=>$id],'fixture');
inventoryCheck(end($fixture->calls)==='delete' && !$panel->run('inventory-list',[],'fixture')['hosts'],
    'removal destroys the local key and removes the host');
$setup=InventorySsh::provisionScript($id,$public.' monitor-inventory-'.$id,'echo test');
inventoryCheck(str_contains($setup,'restrict,command="/bin/sh .ssh/monitor-inventory/'.$id.'.sh"') &&
    !str_contains($setup,'SSH_ORIGINAL_COMMAND'),'enrolled key grants only a fixed read command');
