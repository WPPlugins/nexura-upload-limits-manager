(function($) {
    'use strict';

    if (typeof wp !== 'undefined' && wp.Uploader) {
        var originalInit = wp.Uploader.prototype.init;
        
        wp.Uploader.prototype.init = function() {
            originalInit.apply(this, arguments);
            var uploader = this.uploader;
            
            if (uploader) {
                // When a file is added, generate a deterministic resume ID based on file metadata
                uploader.bind('FilesAdded', function(up, files) {
                    plupload.each(files, function(file) {
                        var nativeFile = file.getNative();
                        var lastModified = nativeFile && nativeFile.lastModified ? nativeFile.lastModified : '0';
                        // Deterministic string across page reloads for the exact same file
                        file.nexura_resume_id = file.name + '_' + file.size + '_' + lastModified;
                    });
                });

                // Before uploading a specific file, set its specific parameters
                uploader.bind('BeforeUpload', function(up, file) {
                    up.settings.multipart_params = up.settings.multipart_params || {};
                    up.settings.multipart_params.nexura_resume_id = file.nexura_resume_id;
                    up.settings.multipart_params.nexura_total_size = file.size;
                });
            }
        };
    }
})(jQuery);
