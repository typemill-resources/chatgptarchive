<?php

namespace Plugins\chatgptarchive;

use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\ResponseInterface as Response;
use Typemill\Plugin;
use Typemill\Models\Validation;
use Typemill\Models\Folder;
use Typemill\Models\StorageWrapper;
use Typemill\Static\Slug;
use Typemill\Extensions\ParsedownExtension;
use ZipArchive;

class chatgptarchive extends Plugin
{
	protected $settings;
	protected $errors = false;

	public static function getSubscribedEvents()
	{
		return [
			'onSystemnaviLoaded' => 'onSystemnaviLoaded',
			'onTwigLoaded'       => 'onTwigLoaded',
		];
	}

	public static function addNewRoutes()
	{
		return [
			[
				'httpMethod' => 'get',
				'route' => '/tm/chatgptarchive',
				'name' => 'chatgptarchive.show',
				'class' => 'Typemill\Controllers\ControllerWebSystem:blankSystemPage',
				'resource' => 'system',
				'privilege' => 'view',
			],
			[
				'httpMethod' => 'get',
				'route' => '/api/v2/getconversations',
				'name' => 'gptconversations.get',
				'class' => 'Plugins\chatgptarchive\chatgptarchive:getChatIndex',
				'resource' => 'system',
				'privilege' => 'view',
			],
			[
				'httpMethod' => 'post',
				'route' => '/api/v2/saveconversations',
				'name' => 'gptconversations.save',
				'class' => 'Plugins\chatgptarchive\chatgptarchive:saveChatIndex',
				'resource' => 'system',
				'privilege' => 'view',
			],
			[
				'httpMethod' => 'post',
				'route' => '/api/v2/uploadconversations',
				'name' => 'gptconversations.post',
				'class' => 'Plugins\chatgptarchive\chatgptarchive:storeChatgptConversations',
				'resource' => 'system',
				'privilege' => 'view',
			],
			[
				'httpMethod' => 'get',
				'route' => '/api/v2/getkeywords',
				'name' => 'gptkeywords.get',
				'class' => 'Plugins\chatgptarchive\chatgptarchive:getKeywords',
				'resource' => 'system',
				'privilege' => 'view',
			],
			[
				'httpMethod' => 'post',
				'route' => '/api/v2/savekeywords',
				'name' => 'gptkeywords.post',
				'class' => 'Plugins\chatgptarchive\chatgptarchive:saveKeywords',
				'resource' => 'system',
				'privilege' => 'view',
			],
			[
				'httpMethod' => 'post',
				'route' => '/api/v2/chat2page',
				'name' => 'chat2page.post',
				'class' => 'Plugins\chatgptarchive\chatgptarchive:chat2Page',
				'resource' => 'system',
				'privilege' => 'view',
			],
		];
	}

	public function onSystemnaviLoaded($navidata)
	{
		$this->addSvgSymbol('<symbol id="icon-download" viewBox="0 0 24 24"><path d="..."/></symbol>');

		$navi = $navidata->getData();

		$navi['Chatgptarchive'] = [
			'title' => 'ChatGPT Archive',
			'routename' => 'chatgptarchive.show',
			'icon' => 'icon-download',
			'aclresource' => 'system',
			'aclprivilege' => 'view',
		];

		if (trim($this->route, "/") == 'tm/chatgptarchive') {
			$navi['Chatgptarchive']['active'] = true;
			$this->addJS('/chatgptarchive/js/vue-chatgptarchive.js');
		}

		$navidata->setData($navi);
	}

	public function onTwigLoaded($data)
	{
		// $this->addCSS('/reclaimchatgpt/css/style.css');
	}

	public function getChatIndex(Request $request, Response $response, $args)
	{
		ini_set('memory_limit', '256M');

		$conversationsFile 	= $this->getPluginDataPath() . 'conversations.json';

		// If full JSON exists, process and delete it
		if (file_exists($conversationsFile))
		{
			$this->processStoredJson();
		}

    	$index = $this->getIndexFile();

		$response->getBody()->write(json_encode([
			'conversations' => $index
		]));

		return $response->withHeader('Content-Type', 'application/json');
	}

	public function saveChatIndex(Request $request, Response $response, $args)
	{
		$params = $request->getParsedBody();

		# validate
		if (!isset($params['index']) or !is_array($params['index'])) {
			return $this->errorResponse($response, 'Missing index');
		}

		$index = $params['index'];
		
		$validationError = false;
		# validate depth
		foreach($index as $conversation)
		{
			if (!is_array($conversation)) {
				return $this->errorResponse($response, 'Index file corrupted: conversation must be an array.');
			}
			$requiredConversationKeys = ['id', 'title', 'created', 'used'];
			foreach ($requiredConversationKeys as $key) {
			    if (!array_key_exists($key, $conversation)) {
					return $this->errorResponse($response, 'Index file corrupted: missing key' . $key . '.');
			    }
			}
			if (!is_string($conversation['id']) || !is_string($conversation['title']) || !is_numeric($conversation['created']) || !is_bool($conversation['used'])) {
				return $this->errorResponse($response, 'Index file corrupted: wrong value types');
			}
		}

		$indexPath  = $this->getPluginDataPath() . 'index.json';

		file_put_contents($indexPath, json_encode($index, JSON_PRETTY_PRINT));

		$response->getBody()->write(json_encode([
			'conversations' => $index
		]));

		return $response->withHeader('Content-Type', 'application/json');
	}

	private function processStoredJson(): bool
	{
		$source     = $this->getPluginDataPath() . 'conversations.json';
		$targetDir  = $this->getPluginDataPath() . 'conversations/';
		$indexPath  = $this->getPluginDataPath() . 'index.json';

		if (!file_exists($source))
		{
			return false;
		}

		$raw  = file_get_contents($source);
		$data = json_decode($raw, true);

		if (json_last_error() !== JSON_ERROR_NONE || !is_array($data))
		{
			return false;
		}

		if (!is_dir($targetDir))
		{
			mkdir($targetDir, 0755, true);
		}

		$index = [];

		$count = 0;
		foreach ($data as $conversation)
		{
			$createTime = $conversation['create_time'] ?? null;

			if (!$createTime)
			{
				// skip conversations without timestamp (or optionally fallback to timestamp)
				continue;
			}

			// Normalize to string in case it's a float
			$id = (string)$createTime;
			$title = $conversation['title'] ?? 'Untitled';

			$filename = $targetDir . $id . '.json';

			if (!file_exists($filename))
			{
				file_put_contents($filename, json_encode($conversation, JSON_PRETTY_PRINT));

				$index[] = [
					'id'      => $id,
					'title'   => $title,
					'created' => $createTime,
					'used'    => false
				];
			}
		}

		// Sort by 'created' descending
		usort($index, fn($a, $b) => $b['created'] <=> $a['created']);

		file_put_contents($indexPath, json_encode($index, JSON_PRETTY_PRINT));
		unlink($source);

		return true;
	}

	public function storeChatgptConversations(Request $request, Response $response, $args)
	{
		ini_set('memory_limit', '256M');

		$params = $request->getParsedBody();

		if (!isset($params['file']) || !isset($params['name'])) {
			return $this->errorResponse($response, 'Missing file or name');
		}

		$extension = pathinfo($params['name'], PATHINFO_EXTENSION);
		$name = basename($params['name']); // sanitize name

		$zipData = base64_decode(preg_replace('#^data:.*?base64,#', '', $params['file']));
		if ($zipData === false) {
			return $this->errorResponse($response, 'Failed to decode ZIP file.');
		}

		$size = strlen($zipData);

		if ($size === 0) {
			return $this->errorResponse($response, 'File is empty');
		}

		$maxsizeMB = 64;
		$maxsizeBytes = $maxsizeMB * 1024 * 1024;
		if ($size > $maxsizeBytes) {
			return $this->errorResponse($response, 'File is bigger than ' . $maxsizeMB . 'MB.');
		}

		if ($extension !== 'zip') {
			return $this->errorResponse($response, 'Only zips are allowed.');
		}

		$tmpDir = sys_get_temp_dir() . '/chatgptarchive_' . uniqid();
		if (!mkdir($tmpDir, 0755, true)) {
			return $this->errorResponse($response, 'Failed to create temporary directory.');
		}

		$zipPath = $tmpDir . '/upload.zip';
		if (file_put_contents($zipPath, $zipData) === false) {
			$this->cleanupDirectory($tmpDir);
			return $this->errorResponse($response, 'Failed to write ZIP file to disk.');
		}

		$finfo = finfo_open(FILEINFO_MIME_TYPE);
		$mtype = finfo_file($finfo, $zipPath);
		finfo_close($finfo);

		if ($mtype === false || !in_array($mtype, ['application/zip', 'application/x-zip-compressed'])) {
			$this->cleanupDirectory($tmpDir);
			return $this->errorResponse($response, 'The mime-type is not allowed or does not match ZIP format.');
		}

		unset($params['file']); // Free memory ASAP
		unset($zipData);

		$zip = new \ZipArchive();
		if ($zip->open($zipPath) !== true) {
			$this->cleanupDirectory($tmpDir);
			return $this->errorResponse($response, 'Failed to open uploaded ZIP archive.');
		}

		$zip->extractTo($tmpDir);
		$zip->close();
		unset($zip); // Free memory

		$jsonPath = $tmpDir . '/conversations.json';
		if (!file_exists($jsonPath)) {
			$this->cleanupDirectory($tmpDir);
			return $this->errorResponse($response, 'conversations.json not found in ZIP archive.');
		}

		$targetDir = $this->getPluginDataPath();

		if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true)) {
			$this->cleanupDirectory($tmpDir);
			return $this->errorResponse($response, 'Failed to create target directory.');
		}

		if (!is_writable($targetDir)) {
			$this->cleanupDirectory($tmpDir);
			return $this->errorResponse($response, 'Target directory is not writable.');
		}

		$targetPath = $targetDir . '/conversations.json';

		if (!rename($jsonPath, $targetPath)) {
			$this->cleanupDirectory($tmpDir);
			return $this->errorResponse($response, 'Failed to move conversations.json.');
		}

		$this->cleanupDirectory($tmpDir);

		$response->getBody()->write(json_encode([
			'message' => 'File extracted and moved successfully.',
			'file' => basename($targetPath)
		]));

		return $response->withHeader('Content-Type', 'application/json')->withStatus(200);
	}

	public function saveKeywords(Request $request, Response $response): Response
	{
	    $parsedBody = $request->getParsedBody();
	    $keywords = $parsedBody['keywords'] ?? [];

		# INPUT VALIDATION
		$validationError = false;
		if (!is_array($keywords)) {
			$validationError = 'Invalid keywords: must be an array.';
		}
		$pattern = '/^[a-zA-Z0-9 _]{1,50}$/';
		foreach ($keywords as $kw) {
		    if (!is_string($kw) || !preg_match($pattern, $kw)) {
				$validationError = "Invalid keyword: '$kw'.";
		    }
		}

		if($validationError)
		{
			return $this->errorResponse($response, $validationError );
		}

	    // Save to Typemill data directory
	    $dataDir = $this->getPluginDataPath(); // adjust if needed
	    if (!is_dir($dataDir))
	    {
	        mkdir($dataDir, 0755, true);
	    }

	    $file = $dataDir . '/chatgpt-keywords.json';
	    file_put_contents($file, json_encode($keywords, JSON_PRETTY_PRINT));

		$response->getBody()->write(json_encode([
			'status' => 'OK.',
		]));

		return $response->withHeader('Content-Type', 'application/json')->withStatus(200);
	}

	public function getKeywords(Request $request, Response $response): Response
	{
	    $dataDir = $this->getPluginDataPath(); // adjust if needed
	    $file = $dataDir . '/chatgpt-keywords.json';
	    $keywords = [];

	    if (file_exists($file))
	    {
	        $json = file_get_contents($file);
	        $storedkeywords = json_decode($json, true);

	        if (is_array($storedkeywords)) {
	            $keywords = $storedkeywords;
	        }
	    }

	    $response->getBody()->write(json_encode([
	        'keywords' => $keywords
	    ]));

	    return $response->withHeader('Content-Type', 'application/json')->withStatus(200);
	}

	public function chat2Page(Request $request, Response $response, $args)
	{
	    $parsedBody 	= $request->getParsedBody();
		$settings 		= $this->getSettings();
		$base_url		= $this->urlinfo['baseurl'];

	    $conversation 	= $parsedBody['conversation'] ?? [];
	    $index        	= $parsedBody['index'] ?? 0;
	    $mode         	= $parsedBody['mode'] ?? 'date';
	    $keywords 		= $parsedBody['keywords'] ?? [];
	    $storageFolder 	= $parsedBody['storageFolder'] ?? 'chatgptarchive';

		# INPUT VALIDATION
		$validationError = false;
		$allowedFolders = ['root', 'chatgptarchive'];
		if (!in_array($storageFolder, $allowedFolders, true)) { 
			$validationError = 'Invalid store location: must be "root" or "chatgptarchive".';
		}
		if (!is_int($index)) { 
			$validationError = 'Invalid index: must be an integer.'; 
		}
		$allowedModes = ['keyword', 'date'];
		if (!in_array($mode, $allowedModes, true)) { 
			$validationError = 'Invalid mode: must be "keywords" or "date".';
		}
		if (!is_array($conversation)) {
			$validationError = 'Invalid conversation: must be an array.';
		}
		$requiredConversationKeys = ['id', 'title', 'created', 'used'];
		foreach ($requiredConversationKeys as $key) {
		    if (!array_key_exists($key, $conversation)) {
				$validationError = "Invalid conversation: missing key '$key'.";
		    }
		}
		if (!is_string($conversation['id']) || !is_string($conversation['title']) || !is_numeric($conversation['created']) || !is_bool($conversation['used'])) {
			$validationError = 'Invalid conversation: wrong value types.';
		}
		# Validate keywords
		if (!is_array($keywords)) {
			$validationError = 'Invalid keywords: must be an array.';
		}
		$pattern = '/^[a-zA-Z0-9 _]{1,50}$/';
		foreach ($keywords as $kw) {
		    if (!is_string($kw) || !preg_match($pattern, $kw)) {
				$validationError = "Invalid keyword: '$kw'.";
		    }
		}

		if($validationError)
		{
			return $this->errorResponse($response, $validationError );
		}

	    /* Conversion is from the index.json file
	   	{
        	"id": "1753275115.2229",
        	"title": "KI basierte Diagnoseans\u00e4tze",
        	"created": 1753275115.222871,
        	"used": false
    	}
    	*/

    	# load and verify the index from request exists in the index.json and the conversations are the same
    	$indexfile = $this->getIndexFile();
    	if(isset($indexfile[$index]))
    	{
    		$storedConversation = $indexfile[$index];
    		if($storedConversation['id'] !== $conversation['id'])
    		{
				return $this->errorResponse($response, 'The conversation in the request is not the same as the stored conversation from index.json');
    		}
    	}

    	# load the specific conversation
    	$conversationPath = $this->getPluginDataPath() . '/conversations/' . $conversation['id'] . '.json';
    	if(!file_exists($conversationPath))
    	{
			return $this->errorResponse($response, 'We did not find the stored conversation with name ' . $conversation['created'] . '.json' );
    	}
		$raw = file_get_contents($conversationPath);
		$fullConversation = json_decode($raw, true) ?? [];
		if(!isset($fullConversation['mapping']))
		{
			return $this->errorResponse($response, 'The stored conversation ' . $conversation['created'] . '.json did not contain a mapping' );
		}

		# process the conversation file to markdown
	    $mapping 		= $fullConversation['mapping'];
	    $qaList 		= [];
	    $rootId 		= $this->findRootNodeId($mapping);
	    $this->traverseConversation($mapping, $rootId, $qaList);
	    $markdown 		= $this->createMarkdown($conversation['title'], $qaList);
		$parsedown 		= new ParsedownExtension($base_url);

	    # Prepare storing in content folder
	    $folder 		= new Folder();
	    $contentPath 	= $this->getContentPath();
	    $contentTree 	= $folder->scanFolder($contentPath);
		$storage 		= new StorageWrapper('\Typemill\Models\Storage');

	    if(!$contentTree or empty($contentTree))
	    {
			return $this->errorResponse($response, 'No content found' );
	    }

		if($storageFolder === 'root')
		{
			$archiveFolderName = '';
			$archiveFolderContent = $contentTree;
		}
		else
		{
		    # get the name of the archiveFolder and create it if not exists
		    $archiveFolderName = $this->getArchiveFolderName($storage, $contentTree);
		    if(!$archiveFolderName)
		    {
				return $this->errorResponse($response, 'Could not create archive folder or index file.');	    	
		    }
		    $archiveFolderContent = [];
		    if(isset($contentTree[$archiveFolderName]))
		    {
		    	$archiveFolderContent = $this->cleanContentTree($contentTree[$archiveFolderName]);
		    }
		}

	    if($mode == 'keyword' && is_array($keywords) && !empty($keywords) )
	    {
	    	$keyword = $this->analyseKeywords($markdown, $keywords);
			$fileparts = $this->getPathForChatWithKeywordMode(
				$storage, 
				$archiveFolderName, 
				$archiveFolderContent, 
				$conversation, 
				$keyword
			);
			if(
				$fileparts === false
				or !isset($fileparts['folderpath'])
				or !isset($fileparts['filename'])
			)
			{
	    		return $this->errorResponse($response, 'Could not create the filepath for date mode.');
			}
	    }
	    else
	    {
			$fileparts = $this->getPathForChatWithDateMode(
				$storage, 
				$archiveFolderName, 
				$archiveFolderContent, 
				$conversation
			);
			if(
				$fileparts === false
				or !isset($fileparts['folderpath'])
				or !isset($fileparts['filename'])
			)
			{
	    		return $this->errorResponse($response, 'Could not create the filepath for date mode.');
			}
	    }

	    $filepath = $fileparts['filepath'] ?? false;
		$folderpath = $fileparts['folderpath'];
		$filename = $fileparts['filename'] . '.md';
	    if(!$filepath)
	    {
	    	# if the file does not exist yet, create it

			$filepath = $this->createMarkdownFile($storage, $folderpath, $filename, $markdown);

		 	if(!$filepath)
		 	{
		    	return $this->errorResponse($response, 'Could not create the markdown file in date mode.');
			}

	    }

		# store index with the conversation-details
		$conversation['used'] = true;
		$conversation['stored'] = $filename;
		$indexfile[$index] = $conversation;
		$indexPath  = $this->getPluginDataPath() . 'index.json';
		file_put_contents($indexPath, json_encode($indexfile, JSON_PRETTY_PRINT));

	    $response->getBody()->write(json_encode([
	        'message' => $filepath
	    ]));

	    return $response->withHeader('Content-Type', 'application/json')->withStatus(200);
	}

	private function analyseKeywords(string $markdown, array $keywords): string
	{
	    $keywordCounts = [];

	    // Extract the title/headline (assumes markdown title is in first line as "# Title")
	    $lines = explode("\n", $markdown);
	    $titleLine = $lines[0] ?? '';
	    $titleLine = trim($titleLine);

	    foreach ($keywords as $keyword) {
	        $cleanKeyword = trim($keyword);
	        if ($cleanKeyword === '') {
	            continue;
	        }

	        // Pattern to match whole words, case-insensitive
	        $pattern = '/\b' . preg_quote($cleanKeyword, '/') . '\b/i';

	        // Count in full markdown
	        $count = preg_match_all($pattern, $markdown);

	        // Boost if keyword also appears in headline
	        if (preg_match($pattern, $titleLine)) {
	            $count += 2; // boost score
	        }

	        if ($count > 0) {
	            $keywordCounts[$cleanKeyword] = $count;
	        }
	    }

	    // Sort keywords by count descending
	    arsort($keywordCounts);

	    if (!empty($keywordCounts)) {
	        $topKeyword = array_key_first($keywordCounts);
	        if ($keywordCounts[$topKeyword] >= 4) {
	            return $topKeyword;
	        }
	    }

	    return 'unsorted';
	}

	private function findRootNodeId(array $mapping): ?string
	{
	    foreach ($mapping as $id => $node)
	    {
	        if (empty($node['parent']))
	        {
	            return $id;
	        }
	    }
	    return null;
	}

	private function getArchiveFolderName($storage, $contentTree)
	{
	    $archiveFolderName 		= false;
	    $folderIndex 			= 0;
	    foreach($contentTree as $key => $content)
	    {
	    	if(stripos($key, 'chatgptarchive') !== false)
	    	{
	    		$archiveFolderName		= $key;
	    		break;
	    	}
	    	$folderIndex++;
	    }

	    # create the archive folder if it does not exist
	    if(!$archiveFolderName)
	    {
	    	$archiveFolderName = '';
	    	if($folderIndex < 10)
	    	{
	    		$archiveFolderName = '0';
	    	}
	    	$archiveFolderName .= $folderIndex . '-chatgptarchive';
			$intro = [
				'# Your ChatGPT Archive',
				'Your conversations from ChatGPT are stored in this folder. Organize and edit your chats as needed. You can also open the AI interface with the button at the top right of the page and use prompts to edit your conversation (e.g. summarize them).',
			];

			$result = $this->createFolderAndIndex($storage, $archiveFolderName, $intro);
			if(!$result)
			{
				$archivFolderName = false;
	    	}
	    }

	    return $archiveFolderName;
	}

	private function getPathForChatWithDateMode($storage, $archiveFolderName, $archiveFolderContent, $conversation)
	{
	    $folderPath 	= false;
	    $currentIndex 	= '00';
	    $lastFolder 	= false;
	    $folderIsFull   = false;
    	$slug 			= Slug::createSlug($conversation['title']);

    	# check the last folder in the chatgpt-folder
	    if(!empty($archiveFolderContent))
	    {
	    	foreach($archiveFolderContent as $key => $content)
	    	{
	    		# if it is a folder
				if(is_array($content))
				{
					if(preg_match('/^\d{2}-chats-\d{8}$/', $key))
					{
						$lastFolder = $key;

						# check if slug name already exists
		               	foreach ($content as $filename)
		                {
		                    if (!is_string($filename)) continue;

		                    $filenameWithoutExtension = pathinfo($filename, PATHINFO_FILENAME);
		                    $filenameWithoutIndex = substr($filenameWithoutExtension, 3); // remove leading "01-"

		                    if ($filenameWithoutIndex === $slug)
		                    {
		                        return [
		                            'folderpath' => $lastFolder,
		                            'filename'   => $filename,
		                            'filepath'   => $lastFolder . DIRECTORY_SEPARATOR . $filename
		                        ];
		                    }
		                }
					}
					$currentIndex = substr($key, 0, 2);
				}
	    		else
	    		{	    			
	    			$filestart = substr($content, 0, 2);
	    			if(is_numeric($filestart))
	    			{
	    				$currentIndex = $filestart;
	    			}
	    		}
	    	}
	    }

    	# if there is a folder
    	if($lastFolder)
    	{
    		$lastFolderContent = $archiveFolderContent[$lastFolder];
    		$numFiles = count($lastFolderContent);
			# if there are less than 70 files in the folder
    		if($numFiles < 70)
    		{
    			$newIndex = $this->getNextIndexForFolder($lastFolderContent);
	    		$folderPath = $archiveFolderName ? $archiveFolderName . DIRECTORY_SEPARATOR . $lastFolder : $lastFolder;
    		}
    		else 
    		{
    			$folderIsFull = true;
    		}
    	}
    	
    	if(!$lastFolder OR $folderIsFull)
    	{
    		# the new index for the new folder
    		$newIndex = str_pad((int)$currentIndex + 1, 2, '0', STR_PAD_LEFT);
    		$intTimestamp = (int) $conversation['created'];
			$formattedDate = date('Ymd', $intTimestamp);
    		$folderName = $newIndex . '-chats-' . $formattedDate;
    		#$folderPath = $archiveFolderName . DIRECTORY_SEPARATOR . $folderName;
	    	$folderPath = $archiveFolderName ? $archiveFolderName . DIRECTORY_SEPARATOR . $folderName : $folderName;
 
			$intro = [
				'# Stored Chats',
				'Please chose chats in this folder.',
			];

			$result = $this->createFolderAndIndex($storage, $folderPath, $intro);
			if(!$result)
			{
				return false;	
	    	}

	    	## new index for the new file is '00';
	    	$newIndex = '01';
    	}
		
		return [
			'folderpath' => $folderPath,
			'filename' => $newIndex . '-' . $slug
		];
	}

	private function getPathForChatWithKeywordMode($storage, $archiveFolderName, $archiveFolderContent, $conversation, $keyword)
	{
	    $slug 				= Slug::createSlug($conversation['title']);
	    $keywordBase 		= strtolower($keyword);
	    $matchingFolders 	= [];
	    $highestFolderIndex = 0;

	    # Step 1: Collect folders for the keyword and determine the highest folder index
	    foreach ($archiveFolderContent as $folderName => $content)
	    {
	        if (!is_array($content)) continue;

	        if (preg_match('/^(\d{2})-' . preg_quote($keywordBase, '/') . '(?:-(\d+))?$/', $folderName, $matches))
	        {
	            $folderIdx = (int)$matches[1];
	            $suffix = isset($matches[2]) ? (int)$matches[2] : 0;
	            $matchingFolders[] = [
	                'folder' => $folderName,
	                'index' => $folderIdx,
	                'suffix' => $suffix,
	                'files' => $content,
	            ];
	            if ($folderIdx > $highestFolderIndex)
	            {
	                $highestFolderIndex = $folderIdx;
	            }

				# check if the file/slug already exists            
				foreach($content as $filename)
				{
				    if (!is_string($filename)) continue;

				    # Remove index and optional file extension
				    $filenameWithoutIndex = preg_replace('/^\d{2}-/', '', $filename);
				    $filenameWithoutExtension = pathinfo($filenameWithoutIndex, PATHINFO_FILENAME);

				    if($filenameWithoutExtension === $slug)
				    {
				        return [
					        'folderpath' => $folderName,
	        				'filename'  => $filename,
				            'filepath' 	=> $folderName . DIRECTORY_SEPARATOR . $filename
				        ];
				    }
				}
	        }
	        else
	        {
	            # Also track highest overall folder index
	            if (preg_match('/^(\d{2})-/', $folderName, $matches))
	            {
	                $idx = (int)$matches[1];
	                if ($idx > $highestFolderIndex)
	                {
	                    $highestFolderIndex = $idx;
	                }
	            }
	        }
	    }

	    # Step 2: Sort by suffix to get latest matching folder
	    usort($matchingFolders, fn($a, $b) => $a['suffix'] <=> $b['suffix']);
	    $latestFolder = end($matchingFolders);
	    $useExisting = false;
	    $fileIndex = '01';

   
	    if ($latestFolder && count($latestFolder['files']) < 70)
	    {
	        # Reuse folder
	        $folderName = $latestFolder['folder'];
	        $folderPath = $archiveFolderName ? $archiveFolderName . DIRECTORY_SEPARATOR . $folderName : $folderName;

	        $fileIndex = $this->getNextIndexForFolder($latestFolder['files']);
	        $useExisting = true;
	    }
    
	    if (!$useExisting)
	    {
	        # Create new folder
	        $newFolderIndex = str_pad($highestFolderIndex + 1, 2, '0', STR_PAD_LEFT);
	        $suffix = $latestFolder ? $latestFolder['suffix'] + 1 : 0;
	        $folderName = $newFolderIndex . '-' . $keywordBase . ($suffix > 0 ? '-' . $suffix : '');
	    	$folderPath = $archiveFolderName ? $archiveFolderName . DIRECTORY_SEPARATOR . $folderName : $folderName;
 
	        $intro = [
	            '# ' . ucfirst($keywordBase),
	            'This folder contains all conversations categorized as "' . $keywordBase . '".',
	        ];

	        $result = $this->createFolderAndIndex($storage, $folderPath, $intro);
	        if (!$result)
	        {
	            return false;
	        }

	        $fileIndex = '01';
	    }

	    return [
	        'folderpath' => $folderPath,
	        'filename'   => $fileIndex . '-' . $slug
	    ];
	}

	private function getNextIndexForFolder(array $folderWithFiles)
	{
        # Find the highest numbered file index
        $maxFileIndex = 0;
        foreach ($folderWithFiles as $file)
        {
            if (!is_string($file)) continue;

            if (preg_match('/^(\d{2})-/', $file, $match))
            {
                $idx = (int)$match[1];
                if ($idx > $maxFileIndex)
                {
                    $maxFileIndex = $idx;
                }
            }
        }
		
		$newIndex = str_pad($maxFileIndex + 1, 2, '0', STR_PAD_LEFT);

		return $newIndex;
	}

	private function cleanContentTree(array $tree): array
	{
	    $cleaned = [];

	    foreach ($tree as $key => $value)
	    {
	        // If it's a folder (subarray), recurse
	        if (is_array($value))
	        {
	            $cleaned[$key] = $this->cleanFolderFiles($value);
	            continue;
	        }

	        // It's a file in the root level (not inside a folder)
	        if (is_string($value)) {
	            $single = $this->cleanFolderFiles([$value]);
	            if (!empty($single)) {
	                $cleaned[$key] = $single;
	            }
	        }
	    }

	    return $cleaned;
	}

	private function cleanFolderFiles(array $files): array
	{
	    $cleaned = [];
	    $baseFiles = [];

	    foreach ($files as $file)
	    {
	        $lower = strtolower($file);

	        // Skip unwanted files
	        if (
	            $lower === 'index.txt' ||
	            $lower === 'index.md' ||
	            $lower === 'index.yaml' ||
	            str_ends_with($lower, '.yaml')
	        ) {
	            continue;
	        }

	        $basename  = pathinfo($file, PATHINFO_FILENAME);
	        $extension = pathinfo($file, PATHINFO_EXTENSION);

	        // Only keep .md if both .md and .txt exist
	        if (isset($baseFiles[$basename])) {
	            // Prefer .md over .txt
	            if ($extension === 'md') {
	                $baseFiles[$basename] = $file;
	            }
	        } else {
	            $baseFiles[$basename] = $file;
	        }
	    }

	    // Reset to a numerically indexed array
	    return array_values($baseFiles);
	}


	private function createFolderAndIndex($storage, $folderPath, $content)
	{
		$folderCreated = $storage->createFolder('contentFolder', $folderPath);
		
		if(!$folderCreated)
		{
			return false;
		}

		$content = json_encode($content);
		# meta ?
		
		$indexCreated = $storage->writeFile('contentFolder', $folderPath, 'index.txt', $content);
	    if(!$indexCreated)
	    {
	    	return false;
	    }

	    return true;
	}


	private function createMarkdownFile($storage, $folderPath, $filename, $content)
	{
		$fileCreated = $storage->writeFile('contentFolder', $folderPath, $filename, $content);
	    if(!$fileCreated)
	    {
	    	return false;
	    }

	    return $folderPath . DIRECTORY_SEPARATOR . $filename;
	}

	private function getIndexFile()
	{
		$indexPath 			= $this->getPluginDataPath() . 'index.json';
		$indexfile = [];
		if (file_exists($indexPath))
		{
			$raw = file_get_contents($indexPath);
			$indexfile = json_decode($raw, true) ?? [];
		}

		return $indexfile;		
	}

	private function traverseConversation(array $mapping, string $currentId, array &$qaList): void
	{
	    if (!isset($mapping[$currentId])) {
	        return;
	    }

	    $node = $mapping[$currentId];

	    // Check for a valid message
	    if (!empty($node['message']))
	    {
	        $message = $node['message'];
	        $role    = $message['author']['role'] ?? '';
	        $parts   = $message['content']['parts'] ?? [];

	        // Only store user or assistant messages with actual content
	        if (in_array($role, ['user', 'assistant']) && !empty(array_filter($parts)))
	        {
	            $qaList[] = [
	                'role' => $role,
	                'text' => implode("\n", $parts)
	            ];
	        }
	    }

	    // Recurse through children regardless of message presence
	    if (!empty($node['children']))
	    {
	        foreach ($node['children'] as $childId)
	        {
	            $this->traverseConversation($mapping, $childId, $qaList);
	        }
	    }
	}

	private function createMarkdown($title, $qaList)
	{
	    $markdown = '# ' . $title . "\n\n";
	    foreach ($qaList as $entry)
	    {
	        if ($entry['role'] === 'user')
	        {
	            $markdown .= "**Prompt**:\n\n" . $entry['text'] . "\n\n";
	        } 
	        elseif ($entry['role'] === 'assistant')
	        {
	            $markdown .= "**Answer**:\n\n" . $entry['text'] . "\n\n";
	        }
	    }

	    return $markdown;
	}

	private function errorResponse(Response $response, string $message, int $code = 400): Response
	{
	    $response->getBody()->write(json_encode([
	        'message' => $message,
	    ]));

	    return $response->withHeader('Content-Type', 'application/json')->withStatus($code);
	}

	private function getPluginDataPath()
	{
		return __DIR__ . '/../../data/chatgptarchive/';
	}

	private function getContentPath()
	{
		return __DIR__ . '/../../content/';
	}

	private function cleanupDirectory(string $dir): void
	{
		if (!is_dir($dir)) return;

		$files = scandir($dir);
		foreach ($files as $file) {
			if ($file !== '.' && $file !== '..') {
				$path = $dir . '/' . $file;
				if (is_dir($path)) {
					$this->cleanupDirectory($path);
				} else {
					unlink($path);
				}
			}
		}
		rmdir($dir);
	}

	private function checkFolder($folder)
	{
		if (!file_exists($folder) && !mkdir($folder, 0755, true)) {
			return false;
		}
		return is_writable($folder) && is_readable($folder);
	}
}
