<?php
if ( ! defined( 'ABSPATH' ) ) exit;

$nexura_stats = Nexura_Upload_Activity_Logger::get_storage_stats();
$nexura_total_gb = number_format( $nexura_stats['total_size'] / ( 1024 * 1024 * 1024 ), 2 );
?>
<div class="postbox" style="padding: 20px; margin-bottom: 20px;">
	<h3 style="margin-top: 0; padding-bottom: 15px; border-bottom: 1px solid #c3c4c7;"><?php esc_html_e( 'Storage Usage Analysis', 'nexura-upload-limits-manager' ); ?></h3>
	<div style="display: flex; flex-direction: column-reverse; align-items: center; gap: 20px; margin-top: 20px;">
		<div style="flex: 1; width: 100%;">
			
			<?php if ( $nexura_stats['total_files'] > 0 ) : ?>
			<table style="width: 100%; max-width: 300px;">
				<?php foreach ( $nexura_stats['categories'] as $nexura_name => $nexura_data ) : 
					if ( $nexura_data['files'] === 0 ) continue;
					$nexura_size_mb = number_format( $nexura_data['size'] / 1048576, 2 );
					if ( $nexura_size_mb > 1024 ) {
						$nexura_size_str = number_format( $nexura_data['size'] / 1073741824, 2 ) . ' GB';
					} else {
						$nexura_size_str = $nexura_size_mb . ' MB';
					}
				?>
				<tr>
					<td style="padding: 5px 0;"><span style="display:inline-block; width: 12px; height: 12px; border-radius: 50%; background: <?php echo esc_attr( $nexura_data['color'] ); ?>; margin-right: 10px;"></span> <?php echo esc_html( $nexura_name ); ?></td>
					<td style="text-align: right; font-weight: bold; padding: 5px 0;"><?php echo esc_html( $nexura_size_str ); ?> / <?php echo esc_html( $nexura_data['files'] ); ?></td>
				</tr>
				<?php endforeach; ?>
			</table>
			<?php else : ?>
				<p style="color: #8c8f94; font-style: italic;"><?php esc_html_e( 'No media files uploaded yet.', 'nexura-upload-limits-manager' ); ?></p>
			<?php endif; ?>
			<div style="margin-top: 20px; text-align: center;">
				<p style="color: #8c8f94; font-size: 12px; margin-bottom: 5px;"><?php esc_html_e( 'Scanned just now', 'nexura-upload-limits-manager' ); ?></p>
				<a href="#" style="display: inline-block; background: #2271b1; color: #fff; padding: 5px 12px; border-radius: 3px; text-decoration: none; font-weight: bold; font-size: 13px;" onclick="location.reload();"><?php esc_html_e( 'Refresh Analytics', 'nexura-upload-limits-manager' ); ?></a>
			</div>
		</div>
		<div style="position: relative; width: 200px; height: 200px; margin: 0 auto;">
			<canvas id="storageChart"></canvas>
			<div style="position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); text-align: center; pointer-events: none; width: 100%;">
				<h2 style="margin: 0; font-size: 20px; font-weight: 600; line-height: 1.2; color: #1d2327;"><?php echo esc_html( $nexura_total_gb ); ?> GB</h2>
				<span style="color: #8c8f94; font-size: 13px; font-weight: 500;">
					<?php 
					/* translators: %d: Number of files */
					printf( esc_html__( '%d Files', 'nexura-upload-limits-manager' ), (int) $nexura_stats['total_files'] ); 
					?>
				</span>
			</div>
		</div>
	</div>
</div>
