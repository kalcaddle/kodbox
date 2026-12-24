kodReady.push(function(){
	Events.bind('explorer.kodApp.before',function(appList){
		// 开启视频转码时，合并 fileThumb 支持转码的格式，让这些格式可以用 DPlayer 打开
		var extList = ("{{config.fileExt}}"+',').split(',');
		var convert = _.get(G, 'fileThumbOption.videoConvert', {});
		if(convert.enabled && convert.extensions){
			extList = extList.concat(String(convert.extensions).split(','));
		}
		extList.push('magnet');
		var extMap = {}, extArr = [];
		_.each(extList,function(ext){
			ext = $.trim(ext);
			if(!ext || extMap[ext]){return;}
			extMap[ext] = true;extArr.push(ext);
		});
		appList.push({
			name:'{{package.id}}',
			title:'{{package.name}}',
			ext:extArr.join(','),
			sort:"{{config.fileSort}}",
			icon:'{{pluginHost}}static/images/icon.png',
			callback:function(path,ext,name){
				var video = {
					url:core.path2url(path,true),
					name:name,
					path:path,
					ext:ext,
					autoSubtitle:"{{config.subtitle}}",
				};
				var appStatic = "{{pluginHost}}static/";
				requireAsync(appStatic+'page.js'+"?v={{package.version}}",function(play){
					play(appStatic,video);
				});
			}
		});
	});
	
	// 磁力链接支持播放; magnet文件扩展名,内容为磁力链接url;
	$.addStyle("i.x-item-icon.x-magnet{background-image:url('{{staticPath}}images/file_icon/icon_file/utorrent.png');}");
});
