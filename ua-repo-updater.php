<?php
if (!defined('ABSPATH')) exit;
if (!class_exists('UA_Repo_Updater')) {
class UA_Repo_Updater {
    private $file,$repo,$slug,$version,$asset,$name,$cache;
    public function __construct($file,$repo,$slug,$version,$asset,$name){
        $this->file=$file;$this->repo=$repo;$this->slug=$slug;$this->version=$version;$this->asset=$asset;$this->name=$name;$this->cache='ua_repo_release_'.md5($repo);
        add_filter('update_plugins_github.com',[$this,'native_update'],10,4);
        add_filter('pre_set_site_transient_update_plugins',[$this,'check_update']);
        add_filter('plugins_api',[$this,'plugin_info'],20,3);
        add_filter('upgrader_source_selection',[$this,'fix_directory'],10,4);
        add_action('upgrader_process_complete',[$this,'clear_cache'],10,2);
    }
    private function release(){
        $c=get_site_transient($this->cache);if(is_array($c)&&!empty($c['tag_name']))return $c;
        $r=wp_remote_get('https://api.github.com/repos/'.$this->repo.'/releases/latest',['timeout'=>12,'headers'=>['Accept'=>'application/vnd.github+json','User-Agent'=>'UA-Repo-Updater/'.$this->slug]]);
        $d=false;if(!is_wp_error($r)&&200===(int)wp_remote_retrieve_response_code($r)){$j=json_decode(wp_remote_retrieve_body($r),true);if(is_array($j)&&!empty($j['tag_name'])&&empty($j['draft'])&&empty($j['prerelease']))$d=$j;}
        if(!is_array($d)){$p=wp_remote_get('https://github.com/'.$this->repo.'/releases/latest',['timeout'=>12,'redirection'=>5,'headers'=>['User-Agent'=>'UA-Repo-Updater/'.$this->slug]]);if(!is_wp_error($p)&&200===(int)wp_remote_retrieve_response_code($p)){if(preg_match('~/'.preg_quote($this->repo,'~').'/releases/tag/([^"?#/<>]+)~i',(string)wp_remote_retrieve_body($p),$m)){$tag=rawurldecode($m[1]);$v=ltrim($tag,'vV');if(preg_match('/^\d+(?:\.\d+){1,3}(?:[-+][A-Za-z0-9.-]+)?$/',$v))$d=['tag_name'=>$tag,'html_url'=>'https://github.com/'.$this->repo.'/releases/tag/'.$tag,'zipball_url'=>'https://github.com/'.$this->repo.'/archive/refs/tags/'.$tag.'.zip','assets'=>[['name'=>$this->asset,'browser_download_url'=>'https://github.com/'.$this->repo.'/releases/download/'.$tag.'/'.$this->asset]],'body'=>''];}}
        }
        if(!is_array($d)||empty($d['tag_name'])){set_site_transient($this->cache,'error',5*MINUTE_IN_SECONDS);return false;}
        set_site_transient($this->cache,$d,15*MINUTE_IN_SECONDS);return $d;
    }
    private function version($r){$v=ltrim(sanitize_text_field($r['tag_name']??''),'vV');return preg_match('/^\d+(?:\.\d+){1,3}(?:[-+][A-Za-z0-9.-]+)?$/',$v)?$v:'';}
    private function package($r){foreach((array)($r['assets']??[]) as $a){if(($a['name']??'')===$this->asset&&!empty($a['browser_download_url']))return esc_url_raw($a['browser_download_url']);}return !empty($r['zipball_url'])?esc_url_raw($r['zipball_url']):'';}
    private function object($plugin,$r,$v){$p=$this->package($r);if(!$p)return false;return (object)['id'=>'https://github.com/'.$this->repo,'slug'=>$this->slug,'plugin'=>$plugin,'version'=>$v,'new_version'=>$v,'url'=>$r['html_url']??'https://github.com/'.$this->repo.'/releases/latest','package'=>$p,'requires'=>'6.0','requires_php'=>'7.4'];}
    public function native_update($update,$data,$plugin,$locales=[]){if($plugin!==plugin_basename($this->file))return $update;$uri=(string)($data['UpdateURI']??'');if(strtolower((string)wp_parse_url($uri,PHP_URL_HOST))!=='github.com'||strcasecmp(trim((string)wp_parse_url($uri,PHP_URL_PATH),'/'),$this->repo)!==0)return $update;$r=$this->release();if(!$r)return $update;$v=$this->version($r);$local=$data['Version']??$this->version;if(!$v||!version_compare($v,$local,'>'))return false;return $this->object($plugin,$r,$v)?:$update;}
    public function check_update($t){if(!is_object($t)||empty($t->checked))return $t;$p=plugin_basename($this->file);if(!isset($t->checked[$p]))return $t;$r=$this->release();if(!$r)return $t;$v=$this->version($r);$plugin_data=get_file_data($this->file,array('Version'=>'Version'),'plugin');$local_version=!empty($plugin_data['Version'])?$plugin_data['Version']:$this->version;
            if($v&&version_compare($v,$local_version,'>')){$o=$this->object($p,$r,$v);if($o)$t->response[$p]=$o;}return $t;}
    public function plugin_info($result,$action,$args){if($action!=='plugin_information'||empty($args->slug)||$args->slug!==$this->slug)return $result;$r=$this->release();if(!$r)return $result;$v=$this->version($r);return (object)['name'=>$this->name,'slug'=>$this->slug,'version'=>$v?:$this->version,'author'=>'<a href="https://uaserver.pp.ua/">UAServer</a>','homepage'=>'https://github.com/'.$this->repo,'download_link'=>$this->package($r),'requires'=>'6.0','requires_php'=>'7.4','sections'=>['description'=>esc_html($this->name),'changelog'=>wp_kses_post(wpautop(make_clickable((string)($r['body']??''))))]];}
    public function fix_directory($source,$remote,$upgrader,$extra){if(is_wp_error($source)||empty($extra['plugin'])||$extra['plugin']!==plugin_basename($this->file))return $source;$target=trailingslashit($remote).$this->slug;if(untrailingslashit($source)==untrailingslashit($target))return $source;global $wp_filesystem;if(!$wp_filesystem){require_once ABSPATH.'wp-admin/includes/file.php';WP_Filesystem();global $wp_filesystem;}if(!$wp_filesystem||$wp_filesystem->exists($target))return new WP_Error('ua_repo_update_dir','Cannot prepare update directory.');if(!$wp_filesystem->move($source,$target,true))return new WP_Error('ua_repo_update_move','Cannot prepare update package.');return trailingslashit($target);}
    public function clear_cache($upgrader,$options){if(($options['action']??'')!=='update'||($options['type']??'')!=='plugin')return;$p=is_array($options['plugins']??null)?$options['plugins']:[];if(in_array(plugin_basename($this->file),$p,true)){delete_site_transient($this->cache);delete_site_transient('update_plugins');}}
}}
