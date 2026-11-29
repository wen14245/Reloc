<?php
declare(strict_types=1);
$config=require dirname(__DIR__).'/config.php';
$email=getenv('RELOC_ADMIN_EMAIL')?:'';
$password=getenv('RELOC_ADMIN_PASSWORD')?:'';
if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)<14){fwrite(STDERR,"Set RELOC_ADMIN_EMAIL and a 14+ character RELOC_ADMIN_PASSWORD.\n");exit(2);}
$pdo=new PDO($config['dsn'],$config['db_user'],$config['db_password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if((int)$pdo->query('SELECT COUNT(*) FROM admin_singleton')->fetchColumn()!==0){fwrite(STDERR,"Administrator is already initialized.\n");exit(3);}
$q=$pdo->prepare('INSERT INTO admin_singleton(singleton_id,email,password_hash,created_at) VALUES(1,?,?,UTC_TIMESTAMP())');
$q->execute([strtolower($email),password_hash($password,PASSWORD_DEFAULT)]);
fwrite(STDOUT,"Initialized the sole Reloc administrator.\n");
