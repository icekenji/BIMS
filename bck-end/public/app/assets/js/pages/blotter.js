/* Incidents & Blotter: administrative records of complaints and mediation. An entry is not
   proof of wrongdoing. Cases stay on the server, which decides who sees each one and which
   actions are possible; opening a case is logged. See app/Models/BlotterCase.php. */
(function(){
  const {ui:X,data:D,util:U,workspaceUI:H,api}=BIMS;
  const page=X.shell({page:'blotter',title:'Incidents & Blotter',crumbs:['Census & Services','Incidents & Blotter'],
    sub:'A blotter entry records what was reported. It is not proof of wrongdoing.',
    actions:'<button class="btn primary" id="new">Record incident</button>'});
  if(!page)return;
  const STATUSES=['Recorded','Under Review','For Mediation','Mediation Scheduled','Resolved','Referred','Closed'];
  const OPEN=STATUSES.slice(0,4);
  const ROLE={complainant:'Complainant',respondent:'Respondent',witness:'Witness'};
  const RESULT={settled:'Settled',not_settled:'Not settled',postponed:'Postponed'};
  const LABEL={record:'Case recorded',note:'Add a note',correct:'Correct the record',assign:'Assign to staff',review:'Start review',mediate:'Send to mediation',
    schedule:'Schedule mediation',session:'Record mediation result',refer:'Refer to another office',close:'Close the case',reopen:'Reopen the case',file:'File added'};
  const PAST={note:'Note added',correct:'Record corrected',assign:'Case assigned',review:'Review started',mediate:'Sent to mediation',schedule:'Mediation scheduled',
    session:'Mediation held',refer:'Case referred',close:'Case closed',reopen:'Case reopened'};
  const alert='<p class="workflow-issue" role="alert" data-issue></p>';
  const today=()=>U.iso(new Date());
  const when=value=>value?X.fmtDate(value.slice(0,10))+(value.length>10?', '+value.slice(11,16):''):'';
  const field=(n,l,t='text',extra={})=>({n,l,t,...extra});
  let info={cases:[],categories:[],no_mediation:[],close_reasons:[],officers:[]};

  function render(){
    try{info=api.listBlotter();}
    catch(error){page.innerHTML='<p class="notice" role="alert">'+X.esc(error.message)+'</p>';return;}
    page.innerHTML='<div id="scope"></div><section class="stats" id="stats"></section><section class="panel workflow-list" id="table"></section>';
    X.table(page.querySelector('#table'),{
      rows:info.cases.map(row=>({...row,id:row.case_no,parties:[...row.complainants,...row.respondents].join(' '),assigned:row.assigned||'Not assigned'})),
      summaryFilters:true,emptyTitle:'No blotter cases',keys:['case_no','category','parties','assigned'],ph:'Search case number, name or category',
      tabs:{k:'status',o:STATUSES},puroks:D.PUROKS,sort:'recorded_at',dir:-1,
      filters:[{k:'purok',l:'Purok',o:D.PUROKS},{k:'category',l:'Category',o:info.categories}],
      onScope(rows,puroks){
        const count=test=>rows.filter(test).length,upcoming=row=>row.status==='Mediation Scheduled';
        page.querySelector('#stats').innerHTML=X.stat({l:'Open cases',v:count(row=>OPEN.includes(row.status)),i:'folder-open',tone:'gold'})+
          X.stat({l:'Mediations scheduled',v:count(upcoming),i:'calendar-clock',tone:'blue'})+
          X.stat({l:'Resolved',v:count(row=>row.status==='Resolved'),i:'handshake',tone:'green'})+
          X.stat({l:'Referred',v:count(row=>row.status==='Referred'),i:'arrow-up-right'});
        page.querySelector('#scope').innerHTML=X.scopeNote(puroks);X.paint();
      },
      cols:[{k:'case_no',l:'Case',lead:true,r:row=>X.person(row.category,row.case_no)},
        {k:'parties',l:'Parties',r:row=>row.confidential?'<span class="lock">'+X.icon('lock')+'Confidential</span>':
          X.esc(row.complainants.join(', '))+'<br><small class="muted">and '+X.esc(row.respondents.join(', '))+'</small>'},
        {k:'date',l:'Incident',r:row=>X.esc(X.fmtDate(row.date)+(row.time?', '+row.time:''))},
        {k:'assigned',l:'Assigned to'},{k:'status',l:'Status',r:row=>X.badge(row.status)},
        {k:'recorded_at',l:'Recorded',r:row=>X.esc(X.fmtDate(row.recorded_at.slice(0,10)))}],
      onRow:row=>open(row.case_id)});
    X.paint();
  }

  /* ---------- Recording and correcting ---------- */
  function partyMarkup(party,index){
    const resident=party.resident&&U.byId[party.resident];
    return '<fieldset class="workflow-member" data-party><legend>Person '+(index+1)+'</legend><div class="grid-form">'+
      H.fields([field('role','Role','select',{o:Object.values(ROLE),req:1}),field('resident','Resident record (if known)','select',{o:choices()}),
        field('name','Full name (or Unknown)','text',{req:1}),field('contact','Contact number'),field('address','Address'),
        field('is_minor','Below 18 years old','check')],
        {...party,role:ROLE[party.role],resident:resident?H.label(resident.id):undefined},'p'+index+'_')+
      '</div><button type="button" class="btn sm" data-remove>Remove person</button></fieldset>';
  }
  const choices=()=>D.residents.filter(row=>X.canIdentifyResident(row)).map(row=>H.label(row.id));
  function readParties(root){
    return [...root.querySelectorAll('[data-party]')].map(box=>{
      const index=box.querySelector('[name]').name.match(/^p(\d+)_/)[1],value=H.extract(box,'p'+index+'_');
      return {role:Object.keys(ROLE).find(key=>ROLE[key]===value.role)||'',resident:H.chosen(value.resident),name:value.name||'',
        contact:value.contact||'',address:value.address||'',is_minor:value.is_minor===true||value.is_minor==='true'};
    });
  }
  function incidentForm(existing,submit){
    const m=X.modal({title:existing?'Correct the record':'Record an incident',sub:existing?X.esc(existing.case_no):'A case number is given when you save.',size:'lg',
      body:'<div class="workflow-stack"><div class="grid-form" data-incident>'+H.fields([
        field('category','Category','select',{o:info.categories,req:1}),field('date','Date of incident','date',{req:1}),field('time','Time (if known)','time'),
        field('purok','Purok','select',{o:D.PUROKS}),field('location','Exact location','text',{req:1}),
        field('narrative','What was reported, in neutral words','textarea',{req:1,span:'all'}),
        ...(existing?[field('reason','Reason for the correction','textarea',{req:1,span:'all'})]:[field('confidential','Keep this case confidential','check')])],
        existing||{date:today()})+'</div>'+
        '<p class="notice" data-confidential hidden>'+X.icon('lock')+'<span>This case will be confidential. Only authorized staff can open it after you save, and you may not be able to see it again.</span></p>'+
        '<h3>People involved</h3><div class="workflow-stack" data-parties></div><div><button type="button" class="btn" data-add>Add person</button></div>'+alert+'</div>',
      foot:'<button class="btn" data-close>Cancel</button><button class="btn primary" id="save-case">'+(existing?'Save correction':'Save case')+'</button>'});
    const target=m.$('[data-parties]');
    function draw(parties){
      target.innerHTML=parties.map(partyMarkup).join('');
      target.querySelectorAll('[data-party]').forEach((box,index)=>{
        box.querySelector('[data-remove]').onclick=()=>draw(readParties(m.el).filter((_,i)=>i!==index));
        box.querySelector('[name$=_resident]').addEventListener('change',event=>{
          const resident=U.byId[H.chosen(event.target.value)];
          if(!resident)return;
          const set=(name,value)=>{box.querySelector('[name$=_'+name+']').value=value||'';};
          set('name',U.fullName(resident));set('contact',resident.contact);
          set('address',[resident.house,resident.street,resident.purok&&X.shortPurok(resident.purok)].filter(Boolean).join(', '));
          box.querySelector('[name$=_is_minor]').checked=resident.age!==''&&resident.age<18;
          warn();
        });
      });
      X.paint();warn();
    }
    function warn(){
      const values=H.extract(m.$('[data-incident]'));
      m.$('[data-confidential]').hidden=!(values.confidential===true||existing?.confidential||info.no_mediation.includes(values.category)||readParties(m.el).some(party=>party.is_minor));
    }
    m.el.addEventListener('change',warn);
    m.$('[data-add]').onclick=()=>draw([...readParties(m.el),{role:'witness'}]);
    m.$('#save-case').onclick=()=>{
      try{
        const values=H.extract(m.$('[data-incident]'));
        submit({...values,confidential:values.confidential===true,parties:readParties(m.el)});
        m.close();
      }catch(error){H.issue(m.el,error);}
    };
    draw(existing?.parties||[{role:'complainant'},{role:'respondent'}]);
  }

  /* ---------- One case ---------- */
  function eventText({action,detail}){
    return ({
      note:()=>detail.note,assign:()=>'To '+detail.assigned,
      schedule:()=>when(detail.session_at)+' at '+detail.venue+', with '+detail.mediator,
      session:()=>RESULT[detail.result]+'. Complainant '+(detail.complainant_present?'present':'absent')+', respondent '+(detail.respondent_present?'present':'absent')+'. '+detail.notes,
      refer:()=>'To '+detail.agency+'. '+detail.reason,close:()=>detail.close_reason+'. '+detail.reason,
      reopen:()=>detail.reason,correct:()=>detail.reason,file:()=>detail.label
    })[action]?.()||'';
  }
  // Under the Katarungang Pambarangay rules, the first mediation period is 15 days from the first meeting.
  function mediationPeriod(item){
    if(!item.first_session||!['For Mediation','Mediation Scheduled'].includes(item.status))return '';
    const end=new Date(item.first_session+'T00:00');end.setDate(end.getDate()+15);
    return X.fmtDate(U.iso(end));
  }
  function printable(item){
    return {title:'Blotter Record',filename:item.case_no,metadata:[['Case number',item.case_no],['Category',item.category],['Status',item.status],
      ['Date and time of incident',when(item.date)+(item.time?', '+item.time:'')],['Recorded',when(item.recorded_at)],['Recorded by',item.recorded_by]],
      sections:[{title:'Incident',fields:[['Location',[item.location,item.purok&&X.shortPurok(item.purok)].filter(Boolean).join(', ')],['Reported statement',item.narrative]]},
        {title:'People involved',fields:item.parties.map(party=>[ROLE[party.role]+(party.is_minor?' (minor)':''),[party.name,party.address,party.contact].filter(Boolean).join(' · ')])},
        {title:'Actions taken',fields:item.events.map(event=>[when(event.at),[PAST[event.action]||LABEL[event.action],eventText(event)].filter(Boolean).join(': ')])}],
      note:'This is an administrative record of what was reported to the barangay. It is not proof of wrongdoing by any person named in it.'};
  }
  function open(id){
    let item;
    try{item=api.getBlotter(id);}
    catch(error){X.toast('Could not open the case',error.message,'err');render();return;}
    const period=mediationPeriod(item),actions=item.actions.filter(action=>action!=='correct');
    const m=X.modal({title:item.category,sub:X.esc(item.case_no),size:'lg',body:'<div class="workflow-stack"><div>'+X.badge(item.status)+
      (item.confidential?' <span class="lock">'+X.icon('lock')+'Confidential</span>':'')+'</div>'+
      H.kv([['Date and time',when(item.date)+(item.time?', '+item.time:'')],['Location',item.location],['Purok',item.purok&&X.shortPurok(item.purok)],
        ['Recorded by',item.recorded_by],['Assigned to',item.assigned||'Not assigned'],...(item.session_at?[['Next mediation',when(item.session_at)]]:[]),
        ...(period?[['15-day mediation period ends',period]]:[])])+
      (info.no_mediation.includes(item.category)?'<p class="notice gold">'+X.icon('triangle-alert')+'<span>This kind of case is not mediated at the barangay. Refer it to the proper office, such as the Women and Children Protection Desk or the social welfare office.</span></p>':'')+
      H.section('What was reported','<p style="white-space:pre-line">'+X.esc(item.narrative)+'</p>')+
      H.section('People involved',H.kv(item.parties.map(party=>[ROLE[party.role]+(party.is_minor?' (minor)':''),[party.name,party.address,party.contact].filter(Boolean).join(' · ')])))+
      H.section('Files',(item.files.length?'<ul>'+item.files.map(file=>'<li><a target="_blank" rel="noopener" href="'+api.blotterFileUrl(id,file.evidence_id)+'">'+
        X.esc(file.label)+'</a> <small class="muted">'+X.esc(file.original_name)+'</small></li>').join('')+'</ul>':'<p>No files.</p>')+
        (item.actions.includes('note')?'<form class="workflow-actions" data-file><input class="input" name="label" aria-label="File description" placeholder="Describe the file" maxlength="60" style="max-width:220px">'+
          '<input class="input" type="file" name="file" aria-label="Choose a file" accept=".pdf,.jpg,.jpeg,.png" style="max-width:260px"><button class="btn sm" type="submit">Add file</button></form>':''))+
      H.section('History','<ol class="doc-hist">'+item.events.map(event=>'<li><b>'+X.esc(PAST[event.action]||LABEL[event.action])+'</b> · '+X.esc(when(event.at)+' · '+event.by)+
        (eventText(event)?'<p style="white-space:pre-line">'+X.esc(eventText(event))+'</p>':'')+'</li>').join('')+'</ol>')+
      (actions.length?'<section class="form-section"><h3>Next step</h3><label class="field"><span class="label">Action</span><select class="input" id="case-action"><option value="">Choose an action</option>'+
        actions.map(action=>'<option value="'+action+'">'+LABEL[action]+'</option>').join('')+'</select></label><div data-action-fields></div>'+
        '<div><button class="btn primary" id="apply" disabled>Save</button></div></section>':'')+alert+'</div>',
      foot:'<button class="btn" data-close>Close</button><button class="btn" id="print">Print record</button>'+
        (item.actions.includes('correct')?'<button class="btn" id="correct">Correct the record</button>':'')});

    function run(work,message){
      try{work();m.close();render();X.toast(message);open(id);}
      catch(error){H.issue(m.el,error);m.$('[data-issue]').scrollIntoView({block:'nearest'});}
    }
    const act=(action,values)=>api.actOnBlotter(id,{...values,action,revision:item.revision});
    const forms={
      note:[field('note','Note','textarea',{req:1,span:'all'})],
      assign:[field('officer','Staff member','select',{o:info.officers.map(officer=>officer.full_name),req:1})],
      schedule:[field('date','Date','date',{req:1}),field('time','Time','time',{req:1}),field('venue','Place','text',{req:1}),field('mediator','Mediator','text',{req:1})],
      session:[field('result','Result','select',{o:Object.values(RESULT),req:1}),field('complainant_present','Complainant was present','check'),
        field('respondent_present','Respondent was present','check'),field('notes','Agreement or what happened','textarea',{req:1,span:'all'})],
      refer:[field('agency','Office or agency','text',{req:1}),field('reason','Reason','textarea',{req:1,span:'all'})],
      close:[field('close_reason','Why it is closed','select',{o:info.close_reasons,req:1}),field('reason','Details','textarea',{req:1,span:'all'})],
      reopen:[field('reason','Reason','textarea',{req:1,span:'all'})]
    };
    const picker=m.$('#case-action'),box=m.$('[data-action-fields]'),apply=m.$('#apply');
    picker?.addEventListener('change',()=>{
      box.innerHTML=forms[picker.value]?'<div class="grid-form">'+H.fields(forms[picker.value],{venue:'Barangay Hall'})+'</div>':'';
      apply.disabled=!picker.value;apply.textContent=LABEL[picker.value]||'Save';X.paint();
    });
    if(apply)apply.onclick=()=>{
      const action=picker.value,values=H.extract(box);
      if(action==='assign')values.staff_id=info.officers.find(officer=>officer.full_name===values.officer)?.staff_id;
      if(action==='session')values.result=Object.keys(RESULT).find(key=>RESULT[key]===values.result);
      run(()=>act(action,values),PAST[action]);
    };
    m.$('#correct')?.addEventListener('click',()=>{m.close();incidentForm(item,values=>{act('correct',values);render();X.toast(PAST.correct);});});
    m.$('#print').onclick=()=>{
      try{api.logBlotterPrint(id);H.printPrintable(printable(item),()=>true);}
      catch(error){H.issue(m.el,error);}
    };
    const upload=m.$('[data-file]');
    if(upload)upload.onsubmit=async event=>{
      event.preventDefault();
      const file=upload.elements.file.files[0];
      if(!file||file.size>5*1024*1024){H.issue(m.el,'Choose a PDF, JPG or PNG file up to 5 MB.');return;}
      const content=await new Promise((resolve,reject)=>{
        const reader=new FileReader();
        reader.onload=()=>resolve(reader.result.split(',')[1]);reader.onerror=()=>reject(reader.error);
        reader.readAsDataURL(file);
      });
      run(()=>api.attachToBlotter(id,{name:file.name,label:upload.elements.label.value,content}),'File added');
    };
  }

  document.querySelector('#new')?.addEventListener('click',()=>incidentForm(null,values=>{
    const created=api.createBlotter(values);
    render();X.toast('Case recorded',created.case_no);
  }));
  render();
})();
