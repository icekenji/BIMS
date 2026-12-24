/* System Status: the real state of this installation, checked on the server each time the
   page opens. See app/Health/SystemStatus.php. */
(function(){
  const {ui:X,workspaceUI:H,api}=BIMS;
  const page=X.shell({page:'system',title:'System Status',crumbs:['Administration','System Status'],
    sub:'Checked when you open this page.',actions:'<button class="btn" id="again">'+X.icon('refresh-cw')+'Check again</button>'});
  if(!page)return;
  const TONE={ok:['green','check'],warn:['gold','triangle-alert'],bad:['red','circle-x']};
  const ABOUT={System:'Whether everything is running',Backups:'Whether your records can be recovered',Security:'What protects the records'};

  function render(){
    let checks;
    try{({checks}=api.systemStatus());}
    catch(error){page.innerHTML='<p class="notice red" role="alert">'+X.esc(error.message)+'</p>';return;}
    const count=state=>checks.filter(check=>check.state===state).length;
    const summary=count('bad')?['red','circle-x',count('bad')+' '+(count('bad')===1?'item needs':'items need')+' attention now.']:
      count('warn')?['gold','triangle-alert','Working. '+count('warn')+' '+(count('warn')===1?'item':'items')+' to fix before keeping real records.']:
      ['green','check','Everything is working.'];
    page.innerHTML='<p class="notice '+summary[0]+'" role="status">'+X.icon(summary[1])+'<span>'+X.esc(summary[2])+'</span></p>'+
      [...new Set(checks.map(check=>check.group))].map(group=>'<section class="panel"><div class="panel-h"><div><h2>'+X.esc(group)+'</h2><p>'+X.esc(ABOUT[group]||'')+'</p></div></div>'+
        '<div class="panel-b"><div class="list">'+checks.filter(check=>check.group===group).map(check=>'<div class="list-item" data-state="'+check.state+'" style="align-items:flex-start">'+
          '<span class="ico" style="background:var(--'+TONE[check.state][0]+'-soft);color:var(--'+TONE[check.state][0]+')">'+X.icon(TONE[check.state][1])+'</span>'+
          '<span class="body"><b>'+X.esc(check.name)+'</b> <span class="badge b-'+TONE[check.state][0]+'">'+X.esc(check.label)+'</span><br><small class="muted">'+X.esc(check.detail)+'</small></span></div>').join('')+
        '</div></div></section>').join('')+restoreMarkup();
    page.querySelectorAll('[data-restore]').forEach(button=>{button.onclick=()=>openRestore(button.dataset.restore);});
    X.paint();
  }

  // Restoring replaces every record, so only a super administrator sees this. The server checks it too.
  const canRestore=(api.staffAccount()?.roles||[]).includes('super_admin');
  const when=backup=>X.fmtDate(backup.at.slice(0,10))+', '+new Date(backup.at.replace(' ','T')).toLocaleTimeString('en-PH',{hour:'numeric',minute:'2-digit'});
  let backups=[],schedule;
  const every=hours=>hours===0?'Off':hours===1?'Every hour':'Every '+hours+' hours';
  function restoreMarkup(){
    if(!canRestore)return '';
    let rows,controls='';
    try{({backups,schedule}=api.listBackups());controls=controlsMarkup();rows=backups.map(backup=>'<div class="list-item"><span class="body"><b>'+X.esc(when(backup))+'</b><br><small class="muted">'+
      Math.max(1,Math.round(backup.bytes/1024)).toLocaleString('en-PH')+' KB</small></span><button class="btn" data-restore="'+X.esc(backup.file)+'">Restore</button></div>').join('');}
    catch(error){rows='<p class="workflow-issue" role="alert">'+X.esc(error.message)+'</p>';}
    return '<section class="panel" id="restore"><div class="panel-h"><div><h2>Back up and restore</h2><p>Restore puts all records back to how they were at that time.</p></div></div>'+
      '<div class="panel-b">'+controls+'<div class="list" style="max-height:340px;overflow:auto">'+(rows||'<p class="muted">No backups yet.</p>')+'</div></div></section>';
  }
  function controlsMarkup(){
    const note=schedule.hours===0?['gold','triangle-alert','Automatic backup is off. Backups are made only when someone presses Back up now.']:
      !schedule.running?['red','circle-x','Automatic backup is chosen, but the scheduled task on the server is not running. Run scripts/install_backup_task.ps1 there.']:
      ['green','check','Automatic backup is on. Next one: about '+when({at:schedule.next})+'.'];
    return '<div class="workflow-stack"><div style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end"><button class="btn primary" id="backup-now">'+X.icon('database')+'Back up now</button>'+
      '<label class="field" style="margin:0"><span class="label">Automatic backup</span><select class="input" id="backup-every">'+
      schedule.choices.map(hours=>'<option value="'+hours+'"'+(hours===schedule.hours?' selected':'')+'>'+every(hours)+'</option>').join('')+'</select></label></div>'+
      '<p class="notice '+note[0]+'" role="status">'+X.icon(note[1])+'<span>'+X.esc(note[2])+'</span></p></div>';
  }
  page.addEventListener('click',async event=>{
    const button=event.target.closest('#backup-now');
    if(!button)return;
    button.disabled=true;button.textContent='Backing up…';
    try{
      const result=await api.backUpNow();
      render();
      if(result.copy_failed)X.toast('Backed up on this computer only','The second copy failed. Check that drive or folder.','warn');
      else X.toast('Backup made');
    }catch(error){render();X.toast('No backup was made',error.message,'warn');}
  });
  page.addEventListener('change',event=>{
    if(event.target.id!=='backup-every')return;
    try{api.setBackupSchedule(Number(event.target.value));X.toast('Automatic backup: '+every(Number(event.target.value)).toLowerCase());}
    catch(error){X.toast('Not saved',error.message,'warn');}
    render();
  });
  function openRestore(file){
    const backup=backups.find(item=>item.file===file);
    const m=X.modal({title:'Restore this backup?',sub:X.esc(when(backup)),body:'<div class="workflow-stack"><div class="notice warn">'+X.icon('triangle-alert')+
      '<span>Everything entered after '+X.esc(when(backup))+' will be replaced. A safety backup of today’s records is made first, so you can go back.</span></div>'+
      '<p class="small">Staff accounts and passwords also return to that date, except your own. Check Users &amp; Permissions afterwards. Everyone is signed out.</p>'+
      '<div class="grid-form">'+H.fields([{n:'password',l:'Your password',t:'password',req:1},{n:'confirm',l:'Type RESTORE to confirm',req:1}])+'</div>'+
      '<p role="status" data-progress></p><p class="workflow-issue" role="alert" data-issue></p></div>',
      foot:'<button class="btn" data-close>Cancel</button><button class="btn danger" id="restore-now">Restore</button>'});
    m.$('[name=password]').type='password';m.$('[name=password]').autocomplete='current-password';m.$('[name=confirm]').autocomplete='off';
    m.$('#restore-now').onclick=async()=>{
      const buttons=m.el.querySelectorAll('button'),busy=on=>{buttons.forEach(button=>{button.disabled=on;});m.$('[data-progress]').textContent=on?'Restoring. Keep this page open; it can take a few minutes.':'';};
      m.$('[data-issue]').textContent='';busy(true);
      try{
        await api.restoreBackup({file,password:m.$('[name=password]').value,confirm:m.$('[name=confirm]').value.trim()});
        sessionStorage.clear();
        location.replace('login.html?reason=restored');
      }catch(error){busy(false);m.$('[data-issue]').textContent=error.message;}
    };
  }
  document.querySelector('#again').onclick=()=>{render();X.toast('Checked again');};
  render();
})();
