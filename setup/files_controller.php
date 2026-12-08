<?php
//Private files for signed-in users, stored in S3 or R2 with kevinkaske/pooch_s3.
//Copy to controllers/files_controller.php, the migration in setup/ to migrations/, the
//view to views/files/index.php and the script to public/assets/js/. See the README.
class FilesController extends ApplicationController{
	use PoochS3\HasStorage;

	//Actions that change data only answer POST, and need the CSRF token
	public $post_only_actions = array('prepare', 'confirm', 'delete');

	//GET /files: your files, and a button to upload more
	function index(){
		$owner = $this->fileOwner();
		if($owner === null){
			$this->halt(403, 'Sign in to see your files.');
			return;
		}
		$this->values['files'] = $this->db->where('owner', $owner)->orderBy('id', 'desc')->get('files');
	}

	//POST /files/prepare (type, size): a link the browser uploads one file to
	function prepare(){
		$owner = $this->fileOwner();
		if($owner === null){
			$this->json(array('error' => 'Sign in to upload files.'), 403);
			return;
		}
		try {
			$upload = $this->storage()->prepareUpload((string)($_POST['type'] ?? ''), (int)($_POST['size'] ?? 0), $owner);
		} catch (PoochS3\Refused $e) {
			$this->json(array('error' => $e->getMessage()), 422);
			return;
		}
		$this->json($upload->toArray());
	}

	//POST /files/confirm (token, filename): record an upload that finished
	function confirm(){
		$owner = $this->fileOwner();
		if($owner === null){
			$this->json(array('error' => 'Sign in to upload files.'), 403);
			return;
		}
		try {
			$file = $this->storage()->confirmUpload((string)($_POST['token'] ?? ''), $owner);
		} catch (PoochS3\Refused $e) {
			$this->json(array('error' => $e->getMessage()), 422);
			return;
		}

		//The same upload can only be recorded once: storage_key is unique
		$existing = $this->db->where('storage_key', $file->key)->getOne('files');
		if($existing){
			$this->json(array('id' => (int)$existing['id']));
			return;
		}
		$filename = trim(preg_replace('/[\x00-\x1f\x7f]/', '', (string)($_POST['filename'] ?? '')));
		$id = $this->db->insert('files', array(
			'owner' => $owner,
			'storage_key' => $file->key,
			'filename' => mb_substr($filename === '' ? 'file' : $filename, 0, 255),
			'content_type' => $file->type,
			'size' => $file->size,
			'created_at' => gmdate('Y-m-d H:i:s'),
		));
		$this->json(array('id' => (int)$id));
	}

	//GET /files/download/ID: a link to your file that works for 5 minutes
	function download(){
		$file = $this->ownFile();
		if(!$file){
			$this->notFound();
			return;
		}
		header('Cache-Control: no-store');
		$this->redirect($this->storage()->link($file['storage_key'], array(
			'filename' => $file['filename'],
			'type' => $file['content_type'],
			'inline' => isset($_GET['view']), //images and PDFs open in the browser; anything else downloads
		)), true);
	}

	//POST /files/delete/ID
	function delete(){
		$file = $this->ownFile();
		if(!$file){
			$this->notFound();
			return;
		}
		$this->storage()->delete($file['storage_key']);
		$this->db->where('id', $file['id'])->delete('files');
		flash('notice', 'Deleted '.$file['filename'].'.');
		$this->redirect('/files');
	}

	//The signed-in user's file with the id in the URL, or null
	protected function ownFile(){
		$owner = $this->fileOwner();
		if($owner === null || !ctype_digit((string)$this->id)){
			return null;
		}
		return $this->db->where('id', (int)$this->id)->where('owner', $owner)->getOne('files');
	}

	//Who owns the files being uploaded and viewed: change this to your app's signed-in user.
	//Returning null means nobody is signed in.
	protected function fileOwner(){
		return isset($_SESSION['user_id']) ? (string)$_SESSION['user_id'] : null;
	}
}
