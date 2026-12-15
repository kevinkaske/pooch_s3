<h1>Your files</h1>

<p>
	<label>Upload a file <input type="file" data-upload-prepare="<?php echo h(basePath()); ?>/files/prepare" data-upload-confirm="<?php echo h(basePath()); ?>/files/confirm"></label>
	<span data-upload-status role="status"></span>
</p>

<?php if(empty($view_data['files'])){ ?>
	<p>No files yet.</p>
<?php }else{ ?>
	<table>
		<thead><tr><th>Name</th><th>Size</th><th>Uploaded</th><th></th></tr></thead>
		<tbody>
		<?php foreach($view_data['files'] as $file){ ?>
			<tr>
				<td><a href="<?php echo h(basePath()); ?>/files/download/<?php echo (int)$file['id']; ?>?view=1"><?php echo h($file['filename']); ?></a></td>
				<td><?php echo h(number_format($file['size'] / 1024, 1)); ?> KB</td>
				<td><?php echo h($file['created_at']); ?> UTC</td>
				<td>
					<a href="<?php echo h(basePath()); ?>/files/download/<?php echo (int)$file['id']; ?>">Download</a>
					<?php if($file['share_url'] === null){ ?>
						<form method="post" action="<?php echo h(basePath()); ?>/files/share/<?php echo (int)$file['id']; ?>" style="display:inline">
							<?php echo csrfField(); ?>
							<button type="submit">Share</button>
						</form>
					<?php }else{ ?>
						<input type="text" readonly size="40" aria-label="Permanent link to <?php echo h($file['filename']); ?>"
							value="<?php echo h($file['share_url']); ?>">
						<form method="post" action="<?php echo h(basePath()); ?>/files/unshare/<?php echo (int)$file['id']; ?>" style="display:inline">
							<?php echo csrfField(); ?>
							<button type="submit">Stop sharing</button>
						</form>
					<?php } ?>
					<form method="post" action="<?php echo h(basePath()); ?>/files/delete/<?php echo (int)$file['id']; ?>" style="display:inline">
						<?php echo csrfField(); ?>
						<button type="submit">Delete</button>
					</form>
				</td>
			</tr>
		<?php } ?>
		</tbody>
	</table>
<?php } ?>

<script src="<?php echo h(basePath()); ?>/assets/js/pooch_s3_upload.js"></script>
