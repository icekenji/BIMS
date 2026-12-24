/* Audit Logs: the protected log kept by the server. Entries cannot be edited or removed
   here, and "Check the log" proves that nobody changed them elsewhere.
   The second view lists the field-by-field changes the staff pages report with a save. */
(function(){
  const {ui:X,util:U,residentWorkflow:W,workspaceUI:H,api}=BIMS;
  const page=X.shell({page:'audit',title:'Audit Logs',crumbs:['Administration','Audit Logs'],sub:'Who did what, and when. Entries cannot be edited or removed.',
    actions:'<button class="btn" id="view-changes">Record changes</button>'});
  if(!page)return;
  const GROUPS={access:'Sign-in and access',accounts:'Staff accounts',residents:'Residents and submissions',documents:'Documents',blotter:'Blotter',other:'Other saves and backups'};
  const ACTIONS={'auth.login':'Signed in','auth.logout':'Signed out','auth.password.rotate':'Changed own password','access.denied':'Tried something not allowed',
    'request.private_access':'Opened own request with PIN','staff.create':'Added a staff account','staff.update':'Changed a staff account','staff.password.reset':'Reset a password',
    'admin.bootstrap':'Set the administrator password','resident.create':'Added a resident','resident.update':'Changed a resident','submission.decide':'Decided on a submission',
    'registration.submit':'Sent a registration','registration.correct':'Sent a correction','shared.save':'Saved records','backup.create':'Made a backup',
    'document.submit':'Requested a document','document.receive':'Received a walk-in request','document.start':'Started a document review','document.resume':'Resumed a document review',
    'document.correction':'Asked for a correction','document.correct':'Sent a document correction','document.hold':'Waiting for requirements','document.save-review':'Saved verification details',
    'document.verify':'Verified a requirement','document.office-correction':'Corrected a request at the office','document.approve':'Approved a document','document.reject':'Rejected a document',
    'document.cancel':'Cancelled a document','document.prepare':'Started preparing a document','document.save-draft':'Saved a prepared document','document.issue':'Issued a document',
    'document.ready':'Marked ready for pickup','document.pay':'Recorded a payment','document.exempt':'Recorded a fee exemption','document.claim':'Checked the claimant',
    'document.release':'Released a document','document.reprint':'Reprinted a document','document.void':'Voided a document','document.revoke':'Revoked a document',
    'blotter.record':'Recorded a blotter case','blotter.open':'Opened a blotter case','blotter.print':'Printed a blotter case','blotter.note':'Added a blotter note',
    'blotter.correct':'Corrected a blotter case','blotter.assign':'Assigned a blotter case','blotter.review':'Started a blotter review','blotter.mediate':'Sent a case to mediation',
    'blotter.schedule':'Scheduled mediation','blotter.session':'Recorded a mediation result','blotter.refer':'Referred a blotter case','blotter.close':'Closed a blotter case',
    'blotter.reopen':'Reopened a blotter case','blotter.file':'Added a blotter file'};
  const SIGN_IN={failed:'Wrong username or password',locked:'Too many wrong tries',granted:'',restricted_must_rotate:'With a temporary password'};
  const ROLES={super_admin:'Super Administrator',system_admin:'System Administrator',barangay_admin:'Barangay Admin',secretary:'Secretary',staff:'Staff',official:'Official'};
  const RECORDS={records:'Residents',requests:'Submissions',visits:'Visits',households:'Households',families:'Families',dwellings:'Dwellings',occupancies:'Occupancies',businesses:'Businesses',
    lifeEvents:'Life events',documents:'Documents',documentConfigurations:'Document types',censusYears:'Census',censusLedger:'Census entries',membershipHistory:'Household history',
    requestAccess:'Private access',aliases:'Merged residents',identityMerges:'Merges',batches:'Imports',users:'Census personnel',role:'Role',status:'Status',name:'Name',username:'Username',members:'People'};
  const title=row=>row.action==='auth.login'&&row.outcome!=='success'?'Failed sign-in':ACTIONS[row.action]||row.action;
  const about=row=>row.action==='auth.login'?SIGN_IN[row.decision]??'':String(row.decision||'').split(' / ').map(part=>ROLES[part]||part).join(' · ');
  const when=at=>X.fmtDate(at.slice(0,10))+', '+at.slice(11,19);
  const filters={group:'',staff_id:'',outcome:'',from:'',to:''};
  let entries=[];

  function showLog(){
    document.querySelector('#view-changes').textContent='Record changes';
    page.innerHTML='<section class="panel"><form class="panel-b workflow-stack" id="filters" novalidate><div class="grid-form">'+
      '<label class="field"><span class="label">Activity</span><select class="input" name="group"><option value="">All</option>'+Object.entries(GROUPS).map(([key,text])=>'<option value="'+key+'">'+X.esc(text)+'</option>').join('')+'</select></label>'+
      '<label class="field"><span class="label">Staff member</span><select class="input" name="staff_id"><option value="">All</option></select></label>'+
      '<label class="field"><span class="label">Result</span><select class="input" name="outcome"><option value="">All</option><option value="success">Done</option><option value="denied">Refused or failed</option></select></label>'+
      '<label class="field"><span class="label">From</span><input class="input" type="date" name="from"></label><label class="field"><span class="label">To</span><input class="input" type="date" name="to"></label></div>'+
      '<div class="workflow-actions"><button type="button" class="btn" id="clear">Clear filters</button><button type="button" class="btn" id="verify" hidden>'+X.icon('shield-check')+'Check the log</button></div>'+
      '<p role="status" data-verified hidden></p></form></section><section class="panel workflow-list" id="table"></section><div class="workflow-actions"><button class="btn" id="older" hidden>Show older entries</button></div>';
    const form=page.querySelector('#filters');
    for(const name of Object.keys(filters))if(name!=='staff_id')form.elements[name].value=filters[name];
    form.onsubmit=event=>event.preventDefault();
    form.onchange=()=>{for(const name of Object.keys(filters))filters[name]=form.elements[name].value;load();};
    form.querySelector('#clear').onclick=()=>{for(const name of Object.keys(filters))filters[name]='';showLog();};
    form.querySelector('#verify').onclick=()=>{
      const note=form.querySelector('[data-verified]');
      note.hidden=false;
      try{
        const result=api.verifyAudit();
        note.className='notice '+(result.intact?'green':'red');
        note.textContent=result.intact?'The log is complete. All '+result.checked+' entries are unchanged.':
          'The log was changed outside the system, at or near entry '+result.broken_at+'. Tell the person who maintains the system, and keep a copy of the database.';
      }catch(error){note.className='notice red';note.textContent=error.message;}
    };
    page.querySelector('#older').onclick=()=>load(true);
    load();
  }

  function load(older=false){
    let result;
    try{result=api.listAudit({...filters,...(older?{before:entries.at(-1).id}:{})});}
    catch(error){page.querySelector('#table').innerHTML='<p class="notice red" role="alert">'+X.esc(error.message)+'</p>';return;}
    entries=older?entries.concat(result.entries):result.entries;
    const people=page.querySelector('[name=staff_id]');
    people.innerHTML='<option value="">All</option>'+result.people.map(person=>'<option value="'+Number(person.staff_id)+'">'+X.esc(person.full_name)+'</option>').join('');
    people.value=filters.staff_id;
    page.querySelector('#verify').hidden=!result.can_verify;
    page.querySelector('#older').hidden=!result.more;
    X.table(page.querySelector('#table'),{rows:entries.map(row=>({...row,title:title(row),result:row.outcome==='success'?'Done':'Refused'})),emptyTitle:'No activity found',
      keys:['title','who','username','record','decision'],ph:'Search the entries shown',pageSize:25,
      cols:[{k:'title',l:'Action',lead:true,r:row=>'<b>'+X.esc(row.title)+'</b>'+(about(row)?'<br><small class="muted">'+X.esc(about(row))+'</small>':'')},
        {k:'at',l:'When',r:row=>X.esc(when(row.at))},{k:'who',l:'Who'},{k:'record',l:'Record',r:row=>X.esc(row.record||'—')},
        {k:'result',l:'Result',r:row=>'<span class="badge b-'+(row.outcome==='success'?'green':'red')+'">'+row.result+'</span>'}],
      onRow:row=>X.modal({title:row.title,size:'lg',body:H.kv([['Entry number',String(row.id)],['When',when(row.at)],['Who',row.who+(row.username?' ('+row.username+')':'')],['Record',row.record],
        ['Details',about(row)],['Result',row.result],...(row.reason?[['Reason',row.reason]]:[]),...row.changes.map(([name,text])=>[RECORDS[name]||name,text.split(' → ').map(part=>ROLES[part]||part).join(' → ')])])+
        (row.withheld?'<p class="small muted">A reason was recorded. Your account cannot see it because it may be about a resident.</p>':''),foot:'<button class="btn" data-close>Close</button>'})});
    X.paint();
  }

  // Before-and-after values are in the staff pages' own list, which the protected log does not repeat.
  function showChanges(){
    document.querySelector('#view-changes').textContent='Protected log';
    const state=W.read(),asOf=W.philippineToday();
    const requests=new Map(state.requests.map(item=>[item.id,item.values]));
    const events=new Map(W.lifeEvents(state).map(item=>[item.id,item.resident]));
    const subjectAllowed=id=>!id||X.canIdentifyResident(
      requests.get(id)||U.byId[events.get(id)||id]||state.records[events.get(id)||id]||{},false,asOf);
    const rows=state.audit.map(event=>{
      const record=String(event.record||'');
      const subjects=[event.residentId,events.get(record),...record.matchAll(/\b(?:RES|SUB)-[\w-]+/gi)].map(id=>Array.isArray(id)?id[0]:id).filter(Boolean);
      const identityChange=(event.before||event.after)&&['dob','first','last','middle','id'].some(field=>
        Object.hasOwn(event.before||{},field)||Object.hasOwn(event.after||{},field));
      if(!subjects.every(subjectAllowed)||(!subjects.length&&identityChange&&!X.can('view-identifiable-minors')))
        return {action:'Restricted resident activity',t:event.t,user:event.user,record:'Restricted',result:event.result};
      return W.canViewReviewAudit(event)?event:{...event,reason:'',before:undefined,after:undefined};
    });
    page.innerHTML='<p class="notice">'+X.icon('info')+'<span>What staff changed in each record, as reported by the pages. Use the protected log to prove who did something.</span></p><section class="panel workflow-list" id="table"></section>';
    X.table(page.querySelector('#table'),{rows,emptyTitle:'No record changes',keys:['t','user','action','record','reason'],
      cols:[{k:'action',l:'Action',lead:true},{k:'t',l:'When'},{k:'user',l:'Staff'},{k:'record',l:'Record'},{k:'result',l:'Result'}],
      onRow:row=>X.modal({title:row.action,size:'lg',body:H.kv([['When',row.t],['Staff',row.user],['Record',row.record],['Reason',row.reason]])+
        (row.before&&row.after?'<table class="t workflow-compare"><thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead><tbody>'+
          W.staffFields.filter(W.canField).filter(field=>row.before[field.n]!==row.after[field.n]).map(field=>'<tr><td>'+H.value(field.l)+'</td><td>'+H.value(row.before[field.n])+'</td><td>'+H.value(row.after[field.n])+'</td></tr>').join('')+
          '</tbody></table>':'')})});
    X.paint();
  }

  let changes=false;
  document.querySelector('#view-changes').onclick=()=>{changes=!changes;(changes?showChanges:showLog)();};
  showLog();
})();
