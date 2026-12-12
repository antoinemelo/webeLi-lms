<?php
declare(strict_types=1);

/** PDF images may come from public HTTP hosts or the two public asset directories only. */
final class PdfAssets extends \Mpdf\AssetFetcher
{
    private array $cache=[];
    private float $deadline;
    private int $bytes=0;
    public function __construct(private string $root,private mixed $resolve=null,private mixed $transport=null)
    {
        $this->deadline=microtime(true)+8;
    }
    public function fetchDataFromPath($path,$originalSrc=null)
    {
        $source=(string)($originalSrc??$path);
        if(isset($this->cache[$source]))return $this->cache[$source];
        if(count($this->cache)>=20||$this->bytes>=20*1024*1024)return '';
        $data='';$root=realpath($this->root);
        if($root&&str_starts_with($source,$root.'/'))$source=substr($source,strlen($root)+1);
        if(ContentBlock::localSource($source)){
            $local=ContentBlock::localFile($source,$this->root);
            if($local&&filesize($local)<=10*1024*1024)$data=(string)file_get_contents($local);
        }elseif(ContentBlock::validAddress($source)){
            $data=$this->remote($source);
        }
        if($this->bytes+strlen($data)>20*1024*1024)$data='';
        $this->bytes+=strlen($data);
        return $this->cache[(string)($originalSrc??$path)]=$data;
    }
    private function remote(string $url): string
    {
        for($redirects=0;$redirects<=2;$redirects++){
            if(microtime(true)>=$this->deadline||!ContentBlock::validAddress($url))return '';
            $parts=parse_url($url);$host=strtolower($parts['host']);$port=(int)($parts['port']??($parts['scheme']==='https'?443:80));
            if(!in_array($port,[80,443],true)||!preg_match('/^[a-z0-9][a-z0-9.-]*$/D',$host))return '';
            // IPv4 addresses are pinned to cURL; private/mixed DNS results and IPv6 literals are refused.
            $addresses=filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)?[$host]:($this->resolve?($this->resolve)($host):@gethostbynamel($host));
            if(!$addresses)return '';
            foreach($addresses as $ip)if(!self::publicIpv4($ip))return '';
            $timeout=min(3.0,$this->deadline-microtime(true));if($timeout<=0)return '';
            $response=$this->transport?($this->transport)($url,$addresses[0],$timeout):$this->request($url,$host,$port,$addresses[0],$timeout);
            if(in_array($response['status'],[301,302,303,307,308],true)){
                $next=trim($response['location']??'');if($next===''||preg_match('/[\x00-\x20\\\\]/',$next))return '';
                $origin=$parts['scheme'].'://'.$host.(isset($parts['port'])?':'.$port:'');
                if(str_starts_with($next,'//'))$url=$parts['scheme'].':'.$next;
                elseif(str_starts_with($next,'/'))$url=$origin.$next;
                elseif(preg_match('~^https?://~i',$next))$url=$next;
                elseif(str_contains($next,':'))return '';
                else $url=$origin.rtrim(str_replace('\\','/',dirname($parts['path']??'/')),'/.').'/'.$next;
                continue;
            }
            $data=$response['body']??'';
            // SVG can itself reference external resources; remotely fetched images must be raster.
            $info=$data!==''&&strlen($data)<=10*1024*1024?@getimagesizefromstring($data):false;
            return $response['status']===200&&$info&&in_array($info['mime']??'',['image/png','image/jpeg','image/gif','image/webp','image/avif','image/bmp'],true)?$data:'';
        }
        return '';
    }
    private static function publicIpv4(string $ip): bool
    {
        if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE))return false;
        [$a,$b,$c]=array_map('intval',explode('.',$ip));
        return $a!==0&&$a<224&&!($a===100&&$b>=64&&$b<=127)
            &&!($a===192&&$b===0&&$c===0)&&!($a===198&&in_array($b,[18,19],true));
    }
    private function request(string $url,string $host,int $port,string $ip,float $timeout): array
    {
        if(!function_exists('curl_init'))return ['status'=>0];
        $body='';$location='';$curl=curl_init($url);
        curl_setopt_array($curl,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,
            CURLOPT_PROXY=>'',CURLOPT_RESOLVE=>[$host.':'.$port.':'.$ip],CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT_MS=>min(1500,(int)($timeout*1000)),CURLOPT_TIMEOUT_MS=>max(1,(int)($timeout*1000)),
            CURLOPT_HTTPHEADER=>['Accept: image/png,image/jpeg,image/gif,image/webp,image/avif,image/bmp'],
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body):int{if(strlen($body)+strlen($chunk)>10*1024*1024)return 0;$body.=$chunk;return strlen($chunk);},
            CURLOPT_HEADERFUNCTION=>static function($handle,string $line)use(&$location):int{if(strncasecmp($line,'Location:',9)===0)$location=trim(substr($line,9));return strlen($line);},
        ]);
        try{$ok=curl_exec($curl);return ['status'=>$ok===false?0:(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE),'body'=>$body,'location'=>$location];}
        finally{curl_close($curl);}
    }
}
