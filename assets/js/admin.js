jQuery(document).ready(function($) {
	// 1. Install Nexura Security
	$("#install-nexura-security").on("click", function(e) {
		e.preventDefault();
		var btn = $(this);
		var is_installed = btn.data("installed") === true || btn.data("installed") === "true";
		btn.text(is_installed ? "Activating..." : "Installing...").prop("disabled", true);
		
		$.post(ajaxurl, {
			action: "nexura_install_security",
			nonce: nexura_admin_vars.install_nonce
		}, function(response) {
			if (response.success) {
				btn.text("Installed & Activated!").css("background-color", "#00b859");
			} else {
				btn.text("Failed! Try Again").prop("disabled", false).css("background-color", "#dc3232");
			}
		});
	});
});

// 3. Initialize Storage Chart
document.addEventListener('DOMContentLoaded', function() {
	var canvas = document.getElementById('storageChart');
	if ( canvas && typeof nexura_admin_vars !== 'undefined' && nexura_admin_vars.chart_labels ) {
		var ctx = canvas.getContext('2d');
		
		var chartLabels = nexura_admin_vars.chart_labels;
		var chartData = nexura_admin_vars.chart_data_size;
		var chartColors = nexura_admin_vars.chart_colors;

		var totalSize = chartData.reduce(function(a, b) { return a + b; }, 0);
		if (totalSize === 0) {
			chartLabels = ['Empty Storage'];
			chartData = [1];
			chartColors = ['#f0f0f1'];
		}

		var data = {
			labels: chartLabels,
			datasets: [{
				data: chartData,
				backgroundColor: chartColors,
				borderWidth: 2,
				borderColor: '#ffffff'
			}]
		};

		new Chart(ctx, {
			type: 'doughnut',
			data: data,
			options: {
				responsive: true,
				maintainAspectRatio: false,
				cutout: '75%',
				plugins: {
					legend: { display: false },
					tooltip: {
						callbacks: {
							label: function(context) {
								var size_mb = (context.raw / 1048576).toFixed(2);
								return context.label + ': ' + size_mb + ' MB';
							}
						}
					}
				}
			}
		});
	}
});
