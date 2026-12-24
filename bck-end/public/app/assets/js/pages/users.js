/* Users & Permissions: the real sign-in accounts, kept on the server. What each role
   may do is fixed there; this page adds people, changes roles and resets passwords. */
(function(){
  const {ui:X,workspaceUI:H,api}=BIMS;
  const page=X.shell({page:'users',title:'Users & Permissions',crumbs:['Administration','Users & Permissions'],
    actions:'<button class="btn primary" id="new">Add staff account</button>'});
  if(!page)return;
  const ROLES={
    super_admin:['Super Administrator','Everything, including all accounts.'],
    system_admin:['System Administrator','Accounts, settings and the audit trail. No resident records.'],
    barangay_admin:['Barangay Admin','All records and decisions, and the accounts below this role.'],
    secretary:['Secretary','Reviews and approves submissions, sees restricted answers, issues documents.'],
    staff:['Staff','Encodes and updates records. Cannot approve or see restricted answers.'],
    official:['Official','Reports only.']
  };
  const STATUS={active:'Active',inactive:'Deactivated',locked:'Deactivated',retired:'Deactivated'};
  const label=role=>ROLES[role]?.[0]||'No role';
  let accounts=[],roles=[];

  function render(){
    try{({accounts,roles}=api.listStaff());}
    catch(error){page.innerHTML='<p class="notice" role="alert">'+X.esc(error.message)+'</p>';return;}
    const rows=accounts.map(account=>({...account,id:account.staff_id,roleLabel:label(account.role),status:STATUS[account.account_status]}));
    const count=status=>rows.filter(row=>row.status===status).length;
    page.innerHTML='<section class="stats">'+X.stat({l:'Active accounts',v:count('Active'),i:'user-check'})+
      X.stat({l:'Deactivated',v:count('Deactivated'),i:'lock'})+'</section><section class="panel workflow-list" id="table"></section>';
    X.table(page.querySelector('#table'),{rows,summaryFilters:true,emptyTitle:'No staff accounts',keys:['full_name','username','email','roleLabel'],
      filters:[{k:'status',l:'Account status',o:['Active','Deactivated']},{k:'roleLabel',l:'Role',o:Object.values(ROLES).map(([name])=>name)}],
      cols:[{k:'full_name',l:'Account',lead:true,r:row=>X.person(row.full_name,row.username+(row.is_self?' (you)':''))},
        {k:'roleLabel',l:'Role'},{k:'status',l:'Status',r:row=>X.badge(row.status)},
        {k:'two_step',l:'Two-step',r:row=>Number(row.two_step)?'Connected':'Not yet'},
        {k:'must_rotate',l:'Password',r:row=>row.must_rotate?'Temporary':'Set by user'},
        {k:'last_sign_in',l:'Last sign-in',r:row=>X.esc(row.last_sign_in?X.fmtDate(row.last_sign_in.slice(0,10)):'Never')}],
      onRow:row=>open(accounts.find(account=>account.staff_id===row.id))});
    X.paint();
  }

  function showPassword(account,password){
    const m=X.modal({title:'Temporary password',size:'sm',body:'<div class="workflow-stack"><p>Give this password to <b>'+X.esc(account.full_name)+
      '</b> privately. It is shown only once, and they must choose their own at the next sign-in.</p>'+
      H.kv([['Username',account.username],['Role to choose at sign-in',signInRole(account.role)]])+
      '<label class="field"><span class="label">Temporary password</span><input class="input" readonly value="'+X.esc(password)+'"></label></div>',
      foot:'<button class="btn" id="copy-password">Copy password</button><button class="btn primary" data-close>Done</button>'});
    const input=m.$('input');
    input.select();
    m.$('#copy-password').onclick=async()=>{
      try{await navigator.clipboard.writeText(password);X.toast('Password copied');}
      catch{input.select();X.toast('Copy it by hand','The browser did not allow copying.','warn');}
    };
  }
  // The sign-in page offers one System Administrator choice for both system roles.
  const signInRole=role=>['super_admin','system_admin'].includes(role)?'System Administrator':label(role);

  function open(account){
    if(account&&!account.manageable){
      X.modal({title:account.full_name,size:'sm',body:H.kv([['Username',account.username],['Role',label(account.role)],['Status',STATUS[account.account_status]]])+
        '<p>'+(account.is_self?'This is your own account. Change your password in Settings; another administrator can change your role or status.':
          'Your account cannot manage this role.')+'</p>',foot:'<button class="btn" data-close>Close</button>'});
      return;
    }
    const choices=roles.map(label);
    const m=X.modal({title:account?'Edit staff account':'Add staff account',sub:account?X.esc(account.username):'',body:'<div class="workflow-stack"><div class="grid-form">'+
      H.fields([...(account?[]:[{n:'username',l:'Username for sign-in',req:1}]),{n:'full_name',l:'Full name',req:1},{n:'email',l:'Email (optional)',t:'email'},
        {n:'role',l:'Role',t:'select',o:choices,req:1},...(account?[{n:'status',l:'Status',t:'select',o:['Active','Deactivated'],req:1}]:[])],
        account?{...account,email:account.email||'',role:label(account.role),status:STATUS[account.account_status]}:{role:label('staff')})+
      '</div><p class="muted" data-role-about></p>'+(account?'<p class="small muted">Changing the role or deactivating the account signs this person out.</p>':
        '<p class="small muted">A temporary password is created and shown to you once.</p>')+'<p class="workflow-issue" role="alert" data-issue></p></div>',
      foot:'<button class="btn" data-close>Cancel</button>'+(account?'<button class="btn" id="reset-password">Reset password</button>'+(Number(account.two_step)?'<button class="btn" id="reset-two-step">Reset two-step</button>':''):'')+
        '<button class="btn primary" id="save-account">'+(account?'Save changes':'Add account')+'</button>'});
    const role=m.$('[name=role]'),about=()=>{m.$('[data-role-about]').textContent=ROLES[roles[choices.indexOf(role.value)]]?.[1]||'';};
    role.addEventListener('change',about);about();
    m.$('#save-account').onclick=()=>{
      try{
        const values=H.extract(m.el),body={full_name:values.full_name,email:values.email||null,role:roles[choices.indexOf(values.role)]||''};
        if(account){
          api.updateStaff(account.staff_id,{...body,status:values.status==='Active'?'active':'inactive',updated_at:account.updated_at});
          m.close();render();X.toast('Account saved');
        }else{
          const username=String(values.username||'').trim(),created=api.createStaff({...body,username});
          m.close();render();showPassword({...body,username},created.temporary_password);
        }
      }catch(error){H.issue(m.el,error);}
    };
    m.$('#reset-two-step')?.addEventListener('click',async()=>{
      if(!await X.confirmBox({title:'Reset two-step sign-in?',text:'Check in person that this is '+X.esc(account.full_name)+'. They will be signed out and connect a new phone at the next sign-in.',ok:'Reset two-step'}))return;
      try{api.resetStaffTwoStep(account.staff_id);m.close();render();X.toast('Two-step sign-in reset');}
      catch(error){H.issue(m.el,error);}
    });
    m.$('#reset-password')?.addEventListener('click',async()=>{
      if(!await X.confirmBox({title:'Reset this password?',text:X.esc(account.full_name)+' will be signed out and will need the new temporary password.',ok:'Reset password'}))return;
      try{
        const {temporary_password:password}=api.resetStaffPassword(account.staff_id);
        m.close();render();showPassword(account,password);
      }catch(error){H.issue(m.el,error);}
    });
  }
  document.querySelector('#new')?.addEventListener('click',()=>open());
  render();
})();
