(function(){
	'use strict';
	var wrap = document.querySelector('.uniom-float');
	if (!wrap) return;
	var btn = wrap.querySelector('.uniom-float-btn');
	var panel = wrap.querySelector('.uniom-float-panel');
	if (!btn || !panel) return;
	function toggle(open){
		panel.hidden = !open;
		btn.setAttribute('aria-expanded', open ? 'true' : 'false');
	}
	btn.addEventListener('click', function(){ toggle(panel.hidden); });
	document.addEventListener('keydown', function(e){ if (e.key === 'Escape' && !panel.hidden) toggle(false); });
	document.addEventListener('click', function(e){ if (!panel.hidden && !wrap.contains(e.target)) toggle(false); });
})();
