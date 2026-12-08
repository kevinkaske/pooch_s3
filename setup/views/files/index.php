<h1>Your files</h1>

<p>
	<label>Upload a file <input type="file" data-upload-prepare="/files/prepare" data-upload-confirm="/files/confirm"></label>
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
				<td><a href="/files/download/<?php echo (int)$file['id']; ?>?view=1"><?php echo h($file['filename']); ?></a></td>
				<td><?php echo h(number_format($file['size'] / 1024, 1)); ?> KB</td>
				<td><?php echo h($file['created_at']); ?> UTC</td>
				<td>
					<a href="/files/download/<?php echo (int)$file['id']; ?>">Download</a>
					<form method="post" action="/files/delete/<?php echo (int)$file['id']; ?>" style="display:inline">
						<?php echo csrfField(); ?>
						<button type="submit">Delete</button>
					</form>
				</td>
			</tr>
		<?php } ?>
		</tbody>
	</table>
<?php } ?>

<script src="/assets/js/pooch_s3_upload.js"></script>
