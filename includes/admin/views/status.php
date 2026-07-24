<?php
if ( ! defined( 'ABSPATH' ) ) exit;

$nexura_status = Nexura_Upload_Manager_Server_Status::get_wp_status();
$nexura_server_status = Nexura_Upload_Manager_Server_Status::get_server_status();
?>
<h2 style="margin-top:0;"><?php esc_html_e( 'WordPress Status', 'nexura-upload-limits-manager' ); ?></h2>
<table class="widefat striped" style="margin-bottom: 30px;">
	<thead>
		<tr>
			<th><?php esc_html_e( 'Title', 'nexura-upload-limits-manager' ); ?></th>
			<th style="width: 100px; text-align: center;"><?php esc_html_e( 'Status', 'nexura-upload-limits-manager' ); ?></th>
			<th><?php esc_html_e( 'Message', 'nexura-upload-limits-manager' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $nexura_status as $nexura_key => $nexura_data ) : ?>
		<tr>
			<td><?php echo esc_html( $nexura_data['title'] ); ?></td>
			<td style="text-align: center;">
				<?php if ( $nexura_data['status'] === 'ok' ) : ?>
					<span class="dashicons dashicons-yes" style="color: #00b859;"></span>
				<?php elseif ( $nexura_data['status'] === 'warning' ) : ?>
					<span class="dashicons dashicons-warning" style="color: #dc3232;"></span>
				<?php else : ?>
					<span class="dashicons dashicons-no" style="color: #dc3232;"></span>
				<?php endif; ?>
			</td>
			<td><?php echo wp_kses_post( $nexura_data['message'] ); ?></td>
		</tr>
		<?php endforeach; ?>
	</tbody>
</table>

<h2><?php esc_html_e( 'Server Status And PHP Status', 'nexura-upload-limits-manager' ); ?></h2>
<table class="widefat striped">
	<thead>
		<tr>
			<th><?php esc_html_e( 'Title', 'nexura-upload-limits-manager' ); ?></th>
			<th style="width: 100px; text-align: center;"><?php esc_html_e( 'Status', 'nexura-upload-limits-manager' ); ?></th>
			<th><?php esc_html_e( 'Message', 'nexura-upload-limits-manager' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $nexura_server_status as $nexura_key => $nexura_data ) : ?>
		<tr>
			<td><?php echo esc_html( $nexura_data['title'] ); ?></td>
			<td style="text-align: center;">
				<?php if ( $nexura_data['status'] === 'ok' ) : ?>
					<span class="dashicons dashicons-yes" style="color: #00b859;"></span>
				<?php elseif ( $nexura_data['status'] === 'warning' ) : ?>
					<span class="dashicons dashicons-warning" style="color: #dc3232;"></span>
				<?php else : ?>
					<span class="dashicons dashicons-no" style="color: #dc3232;"></span>
				<?php endif; ?>
			</td>
			<td><?php echo wp_kses_post( $nexura_data['message'] ); ?></td>
		</tr>
		<?php endforeach; ?>
	</tbody>
</table>
