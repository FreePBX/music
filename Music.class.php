<?php
namespace FreePBX\modules;
use BMO;
use PDO;
// vim: set ai ts=4 sw=4 ft=php:
if(!function_exists('music_list')) {
	include(__DIR__.'/functions.inc.php');
}
class Music implements \BMO {
	/** Extensions to show in the convert to section
	 * Limited on purpose because there are far too many,
	 * Most of which are not supported by asterisk
	 */
	public $convert = ["wav", "sln", "sln16", "sln48", "g722", "ulaw", "alaw", "g729", "gsm"];

	/** @var \FreePBX */
	protected $FreePBX;

	/** @var PDO */
	protected $db;

	/** @var string */
	private $mohdir;

	/** @var string */
	private $varlibdir;

	/** @var string */
	private $mohpath;

	/** @var array */
	private $config;

	private string $tmp = "/tmp";

	private array $message = [];
	private string $lastValidationError = '';
	private const ALLOWED_CUSTOM_APPLICATIONS = [
		'/usr/bin/mpg123',
		'/usr/local/bin/mpg123',
		'/usr/bin/mpg321',
		'/usr/local/bin/mpg321',
		'/usr/bin/madplay',
		'/usr/local/bin/madplay',
		'/usr/bin/ogg123',
		'/usr/local/bin/ogg123',
		'/usr/bin/cvlc',
		'/usr/local/bin/cvlc',
		'/usr/bin/ffmpeg',
		'/usr/local/bin/ffmpeg',
	];

	private const CUSTOM_APPLICATION_PLAYER_FAMILY = [
		'/usr/bin/mpg123' => 'mpg123',
		'/usr/local/bin/mpg123' => 'mpg123',
		'/usr/bin/mpg321' => 'mpg321',
		'/usr/local/bin/mpg321' => 'mpg321',
		'/usr/bin/madplay' => 'madplay',
		'/usr/local/bin/madplay' => 'madplay',
		'/usr/bin/ogg123' => 'ogg123',
		'/usr/local/bin/ogg123' => 'ogg123',
		'/usr/bin/cvlc' => 'cvlc',
		'/usr/local/bin/cvlc' => 'cvlc',
		'/usr/bin/ffmpeg' => 'ffmpeg',
		'/usr/local/bin/ffmpeg' => 'ffmpeg',
	];

	/**
	 * Player options that can read/write files, open control channels, or
	 * otherwise expand the attack surface beyond streaming audio to stdout.
	 */
	private const DISALLOWED_PLAYER_OPTIONS = [
		'mpg123' => [
			'long' => ['streamdump', 'wav', 'outfile', 'au', 'cdr', 'auth-file', 'fifo', 'network', 'output', 'audiodevice'],
			'short' => ['w', 'O', '@', 'o', 'a'],
		],
		'mpg321' => [
			'long' => ['streamdump', 'wav', 'outfile', 'au', 'cdr', 'auth-file', 'fifo', 'network', 'output', 'audiodevice'],
			'short' => ['w', 'O', '@', 'o', 'a'],
		],
		'madplay' => [
			'long' => ['output', 'raw'],
			'short' => ['o'],
		],
		'ogg123' => [
			'long' => ['output'],
			'short' => ['f'],
		],
		'cvlc' => [
			'long' => ['sout', 'lua-config', 'input-slave', 'run'],
			'short' => [],
		],
	];

	private const ALLOWED_FFMPEG_OPTIONS = [
		'-loglevel',
		'-re',
		'-i',
		'-filter:a',
		'-f',
		'-acodec',
		'-ac',
		'-ar',
	];

	public function __construct($freepbx = null) {
		if ($freepbx == null) {
			throw new \Exception("Not given a FreePBX Object");
		}
		$this->FreePBX = $freepbx;
		$this->db = $freepbx->Database;
		$this->mohdir = $freepbx->Config->get('MOHDIR');
		$this->varlibdir = $freepbx->Config->get('ASTVARLIBDIR');
		$this->mohpath = $this->varlibdir.'/'.$this->mohdir;
		$this->config = $this->loadMoHConfig();
		$this->tmp = $this->FreePBX->Config->get("ASTSPOOLDIR") . "/tmp";
		if(!file_exists($this->tmp)) {
			mkdir($this->tmp,0777,true);
		}
	}

	public function setDatabase($pdo){
		$this->db = $pdo;
		return $this;
	}
	public function resetDatabase(){
		$this->db = $this->FreePBX->Database;
		return $this;
	}

	public function showPage() {
		$mh = $this;
		$heading = _("On Hold Music");
		$request = $_REQUEST;
		$request['view'] ??= '';
		$request['action'] ??= '';
		$request['category'] = isset($request['category'])?$this->stripCategory($request['category']):"";
		$request['id'] = $_REQUEST['id'] ?? '';

		$display_mode = "advanced";
		$mode = $this->FreePBX->Config->get("FPBXOPMODE");
		if(!empty($mode)) {
			$display_mode = $mode;
		}
		if($display_mode == "basic") {
			$cat = $this->getCategoryByName("default");
			if(empty($cat)) {
				throw new \Exception("Error in Music on Hold. Cant find default class");
			}
			$request["action"] = 'edit';
			$request['id'] = $cat['id'];
		}
		switch($request["action"]){
			case "edit":
				$media = $this->FreePBX->Media;
				$supported = $media->getSupportedFormats();
				ksort($supported['in']);
				ksort($supported['out']);
				$supportedHTML5 = $media->getSupportedHTML5Formats();
				$convertto = array_intersect($supported['out'], $mh->convert);
				$data = $this->getCategoryByID($request['id']);
				if(empty($data)) {
					$content = load_view(__DIR__.'/views/grid.php', ['message' => $this->message, 'request' => $request]);
					break;
				}
				if($display_mode == "basic") {
					//only files allowed in this mode
					$data['type'] = 'files';
				}
				$heading .= ' - '.$data['category'];
				$path = $this->getCategoryPath($data['category']);
				$files = [];
				foreach($mh->fileList($path) as $f) {
					$i = pathinfo((string) $f);
					$fn = $i['filename'];
					$files[$fn] = strtolower($i['filename']);
				}
				$files = array_values($files);
				$view = ($display_mode == "basic") ? __DIR__.'/views/basic_form.php' : __DIR__.'/views/advanced_form.php';
				$content = load_view($view, ["display_mode" => $display_mode, "files" => $files, "convertto" => $convertto, "supportedHTML5" => implode(",",$supportedHTML5), "supported" => $supported, 'data' => $data]);
			break;
			case "add":
				$content = load_view(__DIR__.'/views/addcatform.php');
			break;
			default:
				$content = load_view(__DIR__.'/views/grid.php', ['message' => $this->message, 'request' => $request]);
			break;
		}
		$request["action"] = ($request["action"] == "delete") ? "" : $request["action"];
		return load_view(__DIR__.'/views/main.php', ['request' => $request, 'heading' => $heading, 'content' => $content]);
	}

	public function doConfigPageInit($page) {
		if(!empty($_REQUEST['action'])) {
			switch($_REQUEST['action']) {
				case "addnew":
					$this->addCategory($_POST['category'],$_POST['type']);
				break;
				case "delete":
					$this->deleteCategory($_REQUEST['id']);
				break;
			}
		}
	}

	public function updateCategoryByID($id, $type, $random = false, $application = '', $format = '') {
		$validated = $this->validateCustomConfiguration((string) ($type ?? ''), (string) ($application ?? ''), (string) ($format ?? ''));
		if(!$validated['valid']) {
			$this->lastValidationError = $validated['message'];
			return false;
		}
		$this->lastValidationError = '';
		$sql = "UPDATE music SET type = :type, random = :random, application = :application, format = :format WHERE id = :id";
		$sth = $this->db->prepare($sql);
		$sth->execute(
			["type" => $validated['type'], 
			"random" => (int) $random ?: 0, 
			"application" => $validated['application'], 
			"format" => $validated['format'], 
			"id" => $id]);
		needreload();
		return true;
	}

	/**
	 * Add Category by generated id
	 *
	 * @param string $name The Category name
	 * @param string $type The Category type
	 * @return void
	 */
	public function addCategory($name,$type) {
		$this->addCategoryById(null, $name,$type);
	}

	/**
	 * Add Category by ID
	 *
	 * @param integer $id The Category ID
	 * @param string $name The Category name
	 * @param string $type The Category type
	 * @return void
	 */
	public function addCategoryById($id, $name,$type) {
		$converted = iconv("UTF-8", "ISO-8859-1//TRANSLIT", $name);
		$name = ($converted !== false) ? $converted : $name;
		$name = preg_replace("/\s+|'+|`+|\\+|\/+|\"+|<+|>+|\?+|\*|\.+|&+|\|/","",$name);
		$name = basename($name);
		$cat = $this->getCategoryByName($name);
		if(!empty($cat)) {
			$this->message = ["type" => "danger", "message" => _("Category Already Exists")];
			return;
		}
		$sql = "INSERT INTO music (`id`, `category`, `type`) VALUES (?, ?,?)";
		$sth = $this->db->prepare($sql);
		$sth->execute([$id, $name, $type]);

		if(!file_exists($this->mohpath . "/" . $name)) {
			mkdir($this->mohpath . "/" . $name);
		}
		needreload();
	}

	public function genConfig() {
		$conf = [];
  $ccc = $this->FreePBX->Config->get("CACHERTCLASSES") ? "yes" : "no";
		$conf["musiconhold_additional.conf"]['general']['cachertclasses'] = $ccc;

		$conf["musiconhold_additional.conf"]['none'] = ["mode" => "files", "sort" => "alpha", "directory" => $this->mohpath."/.nomusic_reserved"];
		if(!file_exists($this->mohpath."/.nomusic_reserved")) {
			mkdir($this->mohpath."/.nomusic_reserved",0777,true);
			copy(__DIR__."/silence.wav",$this->mohpath."/.nomusic_reserved/silence.wav");
			$AMPASTERISKWEBUSER = $this->FreePBX->Config->get("AMPASTERISKWEBUSER");
			$AMPASTERISKUSER = $this->FreePBX->Config->get("AMPASTERISKUSER");
			$AMPASTERISKGROUP = $this->FreePBX->Config->get("AMPASTERISKGROUP");
			$AMPASTERISKWEBGROUP = $this->FreePBX->Config->get("AMPASTERISKWEBGROUP");

			$ampowner = $AMPASTERISKWEBUSER;
			/* Address concerns carried over from amportal in FREEPBX-8268. If the apache user is different
			 * than the Asterisk user we provide permissions that allow both.
			 */
			$ampgroup =  $AMPASTERISKWEBUSER != $AMPASTERISKUSER ? $AMPASTERISKGROUP : $AMPASTERISKWEBGROUP;
			chown($this->mohpath."/.nomusic_reserved",$ampowner);
			chown($this->mohpath."/.nomusic_reserved/silence.wav",$ampowner);
		}

		$categories = $this->getCategories();
		foreach($categories as $cat) {
			$name = $cat['category'];
			switch($cat['type']) {
				case "files":
					$conf["musiconhold_additional.conf"][$name] = ["mode" => $cat['type'], "sort" => ($cat['random']) ? "random" : "alpha", "directory" => $this->getCategoryPath($cat['category'])];
				break;
				case "custom":
					$validated = $this->validateCustomConfiguration((string) ($cat['type'] ?? ''), (string) ($cat['application'] ?? ''), (string) ($cat['format'] ?? ''));
					if(!$validated['valid']) {
						continue 2;
					}
					$conf["musiconhold_additional.conf"][$name] = ["mode" => $validated['type'], "application" => $validated['application'], "format" => $validated['format']];
				break;
			}
		}
		return $conf;
	}

	public function writeConfig($conf){
		$this->FreePBX->WriteConfig($conf);
	}

	/**
	 * Delete Category
	 * @param  integer $id ID of category
	 */
	public function deleteCategory($id) {
		$info = $this->getCategoryByID($id);
		$sql = "DELETE FROM music WHERE id = ?";
		$sth = $this->db->prepare($sql);
		$sth->execute([$id]);
		if(!empty($info['category'])) {
			$path = $this->getCategoryPath(basename((string) $info['category']));
			$this->rmdirr($path);
		}
		needreload();
	}

	/**
	 * Recursively Remove a Directory
	 * @param  string $path The path to remove
	 * @return boolean       True if removed, false if it did not
	 */
	public function rmdirr($path) {
		if($path == $this->mohpath) {
			return false;
		}
		// Sanity check
		if (!file_exists($path)) {
			return false;
		}

		// Simple delete for a file
		if (is_file($path)) {
			return unlink($path);
		}

		// Loop through the folder
		$dir = dir($path);
		while (false !== $entry = $dir->read()) {
			// Skip pointers
			if ($entry == '.' || $entry == '..') {
				continue;
			}

			// Recurse
			$this->rmdirr($path."/".$entry);
		}

		// Clean up
		$dir->close();
		return rmdir($path);
	}

	public function install() {
		$set = [];
  $freepbx_conf = $this->FreePBX->Config;
		if ($freepbx_conf->conf_setting_exists('AMPMPG123')) {
			$freepbx_conf->remove_conf_setting('AMPMPG123');
		}

		// CACHERTCLASSES
		//
		$set['value'] = true;
		$set['defaultval'] =& $set['value'];
		$set['readonly'] = 0;
		$set['hidden'] = 0;
		$set['level'] = 3;
		$set['module'] = 'music';
		$set['category'] = 'System Setup';
		$set['emptyok'] = 0;
		$set['name'] = 'Cache MoH Classes';
		$set['description'] = 'When enabled Asterisk will use 1 instance of moh class for all channels who are using it, decreasing consumable cpu cycles and memory in the process';
		$set['type'] = CONF_TYPE_BOOL;
		$freepbx_conf->define_conf_setting('CACHERTCLASSES',$set,true);

		$sql = "SELECT * FROM music WHERE category = 'default'";
		$sth = $this->db->prepare($sql);
		$sth->execute();
		$default = $sth->fetch(PDO::FETCH_ASSOC);
		if(empty($default)) {
			$random = file_exists($this->mohpath."/.random") ? 1 : 0;
			$sql = "INSERT INTO music (`category`, `type`, `random`) VALUES (?,?,?)";
			$sth = $this->db->prepare($sql);
			$sth->execute(["default", "files", $random]);
		}

		foreach(glob($this->mohpath."/*",GLOB_ONLYDIR) as $cat) {
			$category = basename((string) $cat);
			$sql = "SELECT * FROM music WHERE category = ?";
			$sth = $this->db->prepare($sql);
			$sth->execute([$category]);
			$c = $sth->fetch(PDO::FETCH_ASSOC);
			if(!empty($c)) {
				continue;
			}
			$random = file_exists($cat."/.random") ? 1 : 0;
			$application = "";
			$format = "";
			if(file_exists($cat."/.custom")) {
				$type = "custom";
				$application = file_get_contents($cat."/.custom");
				$application = explode("\n",$application);
				if (isset($application[1])) {
					$format = explode('=',$application[1],2);
					$format = $format[1];
				} else {
					$format = "";
				}
				$application = $application[0];
			} else {
				$type = "files";
			}

			$sql = "INSERT INTO music (`category`, `type`, `random`, `application`, `format`) VALUES (?,?,?,?,?)";
			$sth = $this->db->prepare($sql);
			$sth->execute([$category, $type, $random, $application, $format]);
		}
	}
	public function uninstall() {

	}


	/**
	 * Get all categories
	 * @return [type] [description]
	 */
	public function getCategories(){
		$sql = "SELECT * FROM music";
		$sth = $this->db->prepare($sql);
		$sth->execute();
		$cats = $sth->fetchAll(PDO::FETCH_ASSOC);
		return !empty($cats) ? $cats : [];
	}

	public function ajaxRequest($req, &$setting)
 {
     return match ($req) {
         "gethtml5", "playback", "download", "getJSON", "upload", "deleteCategory", "deletemusic", "save" => true,
         default => false,
     };
 }

	public function ajaxCustomHandler() {
		switch($_REQUEST['command']) {
			case "playback":
			case "download":
				$media = $this->FreePBX->Media();
				$media->getHTML5File($_REQUEST['file']);
			break;
		}
	}

	public function ajaxHandler() {
		switch($_REQUEST['command']) {
			case "deletemusic":
				$category = $this->getCategoryByID($_POST['categoryid']);
				if(empty($category)) {
					return ["status" => false, "message" => _("Invalid category")];
				}
				$path = $this->getCategoryPath($category['category']);
				$name = basename((string) $_POST['name']);
				foreach(glob($path."/".$name."*") as $file) {
					if(!unlink($file)) {
						return ["status" => false, "message" => sprintf(_("Unable to delete %s"),$file)];
						break;
					}
				}
				return ["status" => true];
			break;
			case "save":
				$category = $this->getCategoryByID($_POST['id']);
				if(empty($category)) {
					return ["status" => false, "message" => _("Invalid category")];
				}
				if($_POST['type'] == "files") {
					//do conversions here whooooo
					$media = $this->FreePBX->Media();
					$path = $this->getCategoryPath($category['category']);
					$files = $this->fileList($path);
					foreach($files as $file) {
						$name = pathinfo((string) $file,PATHINFO_FILENAME);
						$media->load($path."/".$file);
						foreach($_POST['codecs'] as $codec) {
							$fpath = $path . "/" .$name.".".$codec;
							if(!file_exists($fpath)) {
								$media->convert($fpath);
							}
						}
					}
				}
				if(!$this->updateCategoryByID($_POST['id'],$_POST['type'], ($_POST['erand'] == "yes"), $_POST['application'], $_POST['format'])) {
					return ["status" => false, "message" => $this->lastValidationError];
				}
				return ["status" => true];
			break;
			case "deleteCategory":
				if(empty($_POST['name']) || empty($_POST['categoryid'])) {
					return ["status" => false];
				}
				$category = $this->getCategoryByID($_REQUEST['categoryid']);
				if(empty($category)) {
					return ["status" => false, "message" => _("Invalid category")];
				}
				$path = $this->getCategoryPath($category['category']);
				$name = basename((string) $_POST['name']);
				foreach(glob($path."/".$name."*") as $file) {
					unlink($file);
				}
				return ["status" => true];
			break;
			case "upload":
				// XXX If the posted file was too large,
				// we will get here, but $_FILES is empty!
				// Specifically, if the file that was posted is
				// larger than 'post_max_size' in php.ini.
				// So, php will throw an error, as index
				// $_FILES["files"] does not exist, because
				// $_FILES is empty.
				if (!isset($_FILES["files"]["error"]) || !is_array($_FILES["files"]["error"])) {
					return ["status" => false, "message" => _("File upload failed")];
				}
				foreach ($_FILES["files"]["error"] as $key => $error) {
					switch($error) {
						case UPLOAD_ERR_OK:
							$extension = pathinfo((string) $_FILES["files"]["name"][$key], PATHINFO_EXTENSION);
							$extension = strtolower($extension);
							$supported = $this->FreePBX->Media->getSupportedFormats();
							$category = $this->getCategoryByID($_POST['id']);
							if(empty($category)) {
								return ["status" => false, "message" => _("Invalid category")];
							}
							$path = $this->getCategoryPath($category['category']);
							$media = $this->FreePBX->Media();
							if(in_array($extension,$supported['in'])) {
								$tmp_name = $_FILES["files"]["tmp_name"][$key];
								$dname = \Media\Media::cleanFileName($_FILES["files"]["name"][$key]);
								$dname = basename((string) $dname);
								$dname = pathinfo($dname,PATHINFO_FILENAME);
								$name = $dname . '.' . $extension;
								move_uploaded_file($tmp_name, $this->tmp."/".$name);
								$media->load($this->tmp."/".$name);
								foreach($_POST['codec'] as $c) {
									$media->convert($path."/".$dname.".".$c);
								}
								unlink($this->tmp."/".$name);
								return ["status" => true, "name" => $dname, "filename" => $name, "formats" => $_POST['codec'], "category" => $category['category'], "categoryid" => $_POST['id']];
							} else {
								return ["status" => false, "message" => _("Unsupported file format")];
								break;
							}
						break;
						case UPLOAD_ERR_INI_SIZE:
							return ["status" => false, "message" => _("The uploaded file exceeds the upload_max_filesize directive in php.ini")];
						break;
						case UPLOAD_ERR_FORM_SIZE:
							return ["status" => false, "message" => _("The uploaded file exceeds the MAX_FILE_SIZE directive that was specified in the HTML form")];
						break;
						case UPLOAD_ERR_PARTIAL:
							return ["status" => false, "message" => _("The uploaded file was only partially uploaded")];
						break;
						case UPLOAD_ERR_NO_FILE:
							return ["status" => false, "message" => _("No file was uploaded")];
						break;
						case UPLOAD_ERR_NO_TMP_DIR:
							return ["status" => false, "message" => _("Missing a temporary folder")];
						break;
						case UPLOAD_ERR_CANT_WRITE:
							return ["status" => false, "message" => _("Failed to write file to disk")];
						break;
						case UPLOAD_ERR_EXTENSION:
							return ["status" => false, "message" => _("A PHP extension stopped the file upload")];
						break;
					}
				}
				return ["status" => false, "message" => _("Can Not Find Uploaded Files")];
			break;
			case "gethtml5":
				$media = $this->FreePBX->Media();
				$category = $this->getCategoryByID($_REQUEST['categoryid']);
				if(empty($category)) {
					return ["status" => false, "message" => _("Invalid category")];
				}
				$path = $this->getCategoryPath($category['category']);
				$file = $path . "/" . basename((string) $_REQUEST['file']);
				if (file_exists($file))	{
					$media->load($file);
					$files = $media->generateHTML5();
					$final = [];
					foreach($files as $format => $name) {
						$final[$format] = "ajax.php?module=music&command=playback&file=".$name;
					}
					return ["status" => true, "files" => $final];
				} else {
					return ["status" => false, "message" => _("File does not exist")];
				}
			break;
			case "getJSON":
				switch ($_REQUEST['jdata']) {
					case 'categories':
						return $this->getCategories();
					break;
					case 'musiclist':
						$category = $this->getCategoryByID($_REQUEST['id']);
						if(empty($category)) {
							return [];
						}
						$path = $this->getCategoryPath($category['category']);
						$files = [];
						$count = 0;
						$list = $this->fileList($path);
						asort($list);
						foreach ($list as $value){
							/*
								Parse the file if there's a name + extension (name.ext)
							*/
							[$fn, $fe] = explode(".",(string) $value);
							if(!empty($fn) && !empty($fe)){
								$fp = pathinfo((string) $value);
								if(!isset($files[$fp['filename']])){
									$files[$fp['filename']] = ['categoryid' => $category['id'], 'category' => $category['category'], 'id' => $count, 'filename' => $value, 'name' => $fp['filename'], 'formats' => [$fp['extension']]];
									$count++;
								} else {
									$files[$fp['filename']]['formats'][] = $fp['extension'];
								}
							}
						}

						return array_values($files);
					break;
					default:
						print json_encode(_("Invalid Request"), JSON_THROW_ON_ERROR);
					break;
				}
			break;
		}
	}

	/**
	 * Get all Music Files for a Category
	 * @param  string $path The full path
	 * @return array       array of files
	 */
	public function getAllMusic($path=null) {
		if ($path === null) {
			global $amp_conf;
			// to get through possible upgrade gltiches, check if set
			if (!isset($amp_conf['MOHDIR'])) {
				$amp_conf['MOHDIR'] = '/mohmp3';
			}
			$path = $amp_conf['ASTVARLIBDIR'].'/'.$amp_conf['MOHDIR'];
		}
		$i = 1;
		$arraycount = 0;
		$filearray = ["default"];

		if (is_dir($path)){
			if ($handle = opendir($path)){
				while (false !== ($file = readdir($handle))){
					if ( ($file != ".") && ($file != "..") && ($file != "CVS") && ($file != ".svn") && ($file != ".git") && ($file != ".nomusic_reserved" ) )
					{
						if (is_dir("$path/$file"))
							$filearray[($i++)] = "$file";
					}
				}
			closedir($handle);
			}
		}
		if (isset($filearray)) {
			sort($filearray);
			// add a none categoy for no music
			if (!in_array("none",$filearray)) {
				$filearray[($i++)] = "none";
			}
			return ($filearray);
		} else {
			return null;
		}
	}

	/**
	 * Get a list of supported files from the provided directory.
	 * @param  string $path path to directory, webroot user must have read permissions
	 * @return array       	list of files or null
	 */
	public function fileList($path){
		$file_array = [];
  $pattern = '';
		$handle = opendir($path) ;
		$supported = $this->FreePBX->Media->getSupportedFormats("AsteriskShell");
		$extensions = $supported['out'];
		//generate the pattern to look for.
		$pattern = '/(\.'.implode('|\.',$extensions).')$/i';
		//store file names that match pattern in an array
		$i = 0;
		while (($file = readdir($handle))!==false) {
			if ($file != "." && $file != "..") {
				if(preg_match($pattern,$file)) {
					$file_array[$i] = $file; //pattern is matched store it in file_array.
					$i++;
				}
			}
		}
		closedir($handle);
		return $file_array ?? [];  //return the size of the array
	}

	public function getActionBar($request) {
		$display_mode = "advanced";
		$mode = $this->FreePBX->Config->get("FPBXOPMODE");
		if(!empty($mode)) {
			$display_mode = $mode;
		}
		if($display_mode == "basic") {
			$request['action'] = 'edit';
		}
		$buttons = [];
		switch($request['display']) {
			case 'music':
				$buttons = ['delete' => ['name' => 'delete', 'id' => 'delete', 'value' => _('Delete')], 'reset' => ['name' => 'reset', 'id' => 'reset', 'value' => _('Reset')], 'submit' => ['name' => 'submit', 'id' => 'submit', 'value' => _('Submit')]];
				if ($display_mode != "basic" && (empty($request['id'])||($request['id'] == '1'))) {
					unset($buttons['delete']);
				}
				$request['action'] ??= '';
				switch ($request['action']) {
					case 'add':
					case 'edit':
					case 'updatecategory':
					case 'addstream':
						/*if we match the above case(s) nothing to do*/
					break;
					default:
						/*If we don't match we return an empty array a.k.a no buttons*/
						$buttons = [];
					break;
				}
			break;
		}
		return $buttons;
	}

	/**
	 * Get Category by Name
	 * @param  string $name The category name
	 * @return array       Array of category data
	 */
	public function getCategoryByName($name) {
		$sql = "SELECT * FROM music WHERE category = ?";
		$sth = $this->db->prepare($sql);
		$sth->execute([$name]);
		return $sth->fetch(PDO::FETCH_ASSOC);
	}

	/**
	 * Get Category by ID
	 * @param  int $name The ID
	 * @return array       Array of category data
	 */
	public function getCategoryByID($id) {
		$sql = "SELECT * FROM music WHERE id = ?";
		$sth = $this->db->prepare($sql);
		$sth->execute([$id]);
		return $sth->fetch(PDO::FETCH_ASSOC);
	}

	/**
	 * Strip category of invalid characters
	 * @param  string $category [description]
	 * @return [type]           [description]
	 */
	private function stripCategory($category) {
		return basename(htmlspecialchars(strtr($category," ./\"\'\`", "------")));
	}

	private function validateCustomConfiguration(string $type, string $application, string $format): array {
		$type = strtolower(trim($type));
		if(!in_array($type, ['files', 'custom'], true)) {
			return ["valid" => false, "message" => _("Invalid music on hold type"), "type" => "", "application" => "", "format" => ""];
		}

		if($type === 'files') {
			return ["valid" => true, "message" => "", "type" => "files", "application" => "", "format" => ""];
		}

		$application = trim($application);
		$format = trim($format);

		if($application === '') {
			return ["valid" => false, "message" => _("Please enter a valid application command and arguments"), "type" => "custom", "application" => "", "format" => ""];
		}
		if(strlen($application) > 255) {
			return ["valid" => false, "message" => _("Application command is too long"), "type" => "custom", "application" => "", "format" => ""];
		}
		if(preg_match('/[\x00-\x1F\x7F]/', $application)) {
			return ["valid" => false, "message" => _("Application command contains unsupported control characters"), "type" => "custom", "application" => "", "format" => ""];
		}
		if(preg_match('/[;&|`$<>]/', $application)) {
			return ["valid" => false, "message" => _("Application command contains unsupported shell characters"), "type" => "custom", "application" => "", "format" => ""];
		}

		$parts = preg_split('/\s+/', $application);
		$binary = $parts[0] ?? '';
		if(!in_array($binary, self::ALLOWED_CUSTOM_APPLICATIONS, true)) {
			return ["valid" => false, "message" => _("Application command is not in the allowed list"), "type" => "custom", "application" => "", "format" => ""];
		}

		foreach($parts as $part) {
			if($part === '') {
				continue;
			}
			if(!preg_match('/^[A-Za-z0-9@%_+=:,.\/~?-]+$/', $part)) {
				return ["valid" => false, "message" => _("Application command contains invalid characters"), "type" => "custom", "application" => "", "format" => ""];
			}
		}

		if($this->applicationUsesDisallowedPlayerOption($binary, $parts)) {
			return ["valid" => false, "message" => _("Application command contains a disallowed player option"), "type" => "custom", "application" => "", "format" => ""];
		}

		if((self::CUSTOM_APPLICATION_PLAYER_FAMILY[$binary] ?? null) === 'ffmpeg' && !$this->validateFfmpegCommand($parts)) {
			return ["valid" => false, "message" => _("Invalid FFmpeg command. Required format: ".
					"ffmpeg -loglevel quiet -re -i <http|https URL> -filter:a volume=<value> -f s16le -acodec pcm_s16le -ac 1 -ar 8000 -"),"type" => "custom", "application" => "", "format" => ""];
		}

		if($format !== '' && !preg_match('/^[A-Za-z0-9_-]{1,32}$/', $format)) {
			return ["valid" => false, "message" => _("Please enter a valid format"), "type" => "custom", "application" => "", "format" => ""];
		}

		return ["valid" => true, "message" => "", "type" => "custom", "application" => $application, "format" => $format];
	}

	private function applicationUsesDisallowedPlayerOption(string $binary, array $parts): bool {
		$family = self::CUSTOM_APPLICATION_PLAYER_FAMILY[$binary] ?? null;
		if($family === null) {
			return false;
		}

		$rules = self::DISALLOWED_PLAYER_OPTIONS[$family] ?? null;
		if($rules === null) {
			return false;
		}

		foreach(array_slice($parts, 1) as $part) {
			if($part === '' || $part === '-') {
				continue;
			}
			if(str_starts_with($part, '--')) {
				$option = substr($part, 2);
				$equals = strpos($option, '=');
				if($equals !== false) {
					$option = substr($option, 0, $equals);
				}
				if(in_array($option, $rules['long'], true)) {
					return true;
				}
				continue;
			}
			if(!str_starts_with($part, '-') || strlen($part) === 1) {
				continue;
			}

			$cluster = substr($part, 1);
			if($cluster !== '' && in_array($cluster[0], $rules['short'], true)) {
				return true;
			}
			if(preg_match('/^([a-zA-Z]+)/', $cluster, $matches) !== 1) {
				continue;
			}
			foreach(str_split($matches[1]) as $option) {
				if(in_array($option, $rules['short'], true)) {
					return true;
				}
			}
		}

		return false;
	}

		/**
		 * Check and verify only FFMpeg whitelisted options are allowed
		 * Only configurable options:
		 *    -i <stream URL>
		 *    -filter:a volume=<value>
		 * Force the following switches to match compatible sound output:
		 *    -loglevel quiet (No logging)
		 *    -re (force the readrate at native, rather than resampling)
		 *    -f s16le (Force audio format)
		 *    -acodec pcm_s16le (Force audio codec)
		 *    -ac 1 (Force to mono)
		 *    -ar 8000 (Force sammple rate to match recommended)
		 */
	private function validateFfmpegCommand(array $parts): bool {
		// Verify all switches are approved
		foreach ($parts as $part) {
			if ($part === '-') {
				continue;
			}
			if (!str_starts_with($part, '-')) {
				continue;
			}
			if (!in_array($part, self::ALLOWED_FFMPEG_OPTIONS, true)) {
				return false;
			}
		}
		// Verify required options exist
		foreach (self::ALLOWED_FFMPEG_OPTIONS as $required) {
			if (!in_array($required, $parts, true)) {
				return false;
			}
		}
		// Validate URL
		$idx = array_search('-i', $parts, true);
		$url = $parts[$idx + 1] ?? '';
		if (!preg_match('/^https?:\/\/[^\s]+$/i', $url)) {
			return false;
		}
		// Validate loglevel
		$idx = array_search('-loglevel', $parts, true);
		if (($parts[$idx + 1] ?? '') !== 'quiet') {
			return false;
		}
		// Validate volume filter
		$idx = array_search('-filter:a', $parts, true);
		if (!preg_match('/^volume=[0-9]+(\.[0-9]+)?$/',
			($parts[$idx + 1] ?? '')
		)) {
			return false;
		}
		// Force output format
		$idx = array_search('-f', $parts, true);
		if (($parts[$idx + 1] ?? '') !== 's16le') {
			return false;
		}
		// Force codec
		$idx = array_search('-acodec', $parts, true);
		if (($parts[$idx + 1] ?? '') !== 'pcm_s16le') {
			return false;
		}
		// Force mono
		$idx = array_search('-ac', $parts, true);
		if (($parts[$idx + 1] ?? '') !== '1') {
			return false;
		}
		// Force 8k sample rate
		$idx = array_search('-ar', $parts, true);
		if (($parts[$idx + 1] ?? '') !== '8000') {
			return false;
		}
		// Must output to stdout
		if (end($parts) !== '-') {
			return false;
		}
		return true;
	}

	private function getCategoryPath($category=null) {
		$path = $this->mohpath;
		if(!empty($category) && $category != 'default'){
			$path .= '/'.basename((string) $category);
		}
		return $path;
	}

	private function loadMoHConfig() {
		$path = $this->FreePBX->Config->get('ASTETCDIR');
		if(file_Exists($path."/musiconhold_additional.conf")) {
			$lc = $this->FreePBX->LoadConfig("musiconhold_additional.conf");
			return $lc->ProcessedConfig;
		} else {
			return [];
		}
	}

	public function getRightNav($request) {
		if(isset($request['action']) && ($request['action'] == 'edit' || $request['action'] == 'add' || $request['action'] == 'updatecategory' || $request['action'] == 'addstream')){
			return load_view(__DIR__."/views/bootnav.php",['request' => $request]);
		}
	}
}
