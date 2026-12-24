(function(){
  const {ui:X,data:D,residentWorkflow:W,workspaceUI:H,util:U}=BIMS;
  const page=X.shell({page:'migration',title:'Record Migration',crumbs:['Administration','Record Migration'],actions:'<a class="btn" href="submissions.html">Review staged records</a><button class="btn primary" id="paper">Encode paper record</button>'});
  if(!page)return;
  let sheets=[],selected='',filename='',revision=0;
  const fields=W.staffFields.filter(W.canField);
  page.innerHTML='<section class="panel"><div class="panel-h"><div><h2>Import existing records</h2><p>Fill in the Excel form, or use your own CSV or Excel file. BIMS lists the people it found, then you click Import.</p></div><div class="workflow-actions"><a class="btn primary" href="BIMS-Import-Template.xlsx" download>'+X.icon('download')+'Excel form</a><a class="btn" href="migration-template.csv" download>CSV template</a></div></div><div class="panel-b workflow-stack"><div class="field"><label for="migrationFile">Spreadsheet</label><input class="input" id="migrationFile" type="file" accept=".csv,.xlsx"></div><p id="fileIssue" class="workflow-issue" role="alert"></p><details id="columns" hidden><summary>Check or change the columns</summary><div class="workflow-stack"><div id="sheet"></div><div id="mapping"></div></div></details></div></section><section class="panel" id="preview" hidden></section><section class="panel" id="history"></section>';
  const file=page.querySelector('#migrationFile'),issue=page.querySelector('#fileIssue'),preview=page.querySelector('#preview'),columns=page.querySelector('#columns');
  function csv(text){
    text=text.replace(/^\uFEFF/,'');let rows=[],row=[],pos=0;const pattern=/("(?:[^"]|"")*"|[^",\r\n]*)(,|\r\n|\n|\r|$)/gy;
    while(pos<text.length){pattern.lastIndex=pos;const m=pattern.exec(text);if(!m||pattern.lastIndex===pos)throw Error('Invalid quoted CSV cell.');pos=pattern.lastIndex;row.push(m[1].startsWith('"')?m[1].slice(1,-1).replace(/""/g,'"'):m[1]);if(m[2]!==','){rows.push(row);row=[];}}
    if(row.length)rows.push([...row,'']);return rows;
  }
  // Read ordinary .xlsx OOXML workbooks locally. No data leaves the browser.
  // Supports shared/inline strings, numbers and cached values; formulas are never executed.
  async function workbook(buffer){
    const bytes=new Uint8Array(buffer),dv=new DataView(buffer),files=new Map();
    let end=-1;for(let i=bytes.length-22;i>=Math.max(0,bytes.length-65557);i--)if(dv.getUint32(i,true)===0x06054b50){end=i;break;}
    if(end<0)throw Error('Invalid Excel workbook.');
    let pos=dv.getUint32(end+16,true),entries=dv.getUint16(end+10,true);
    if(entries>1000)throw Error('Workbook has too many ZIP entries.');
    const dec=new TextDecoder();
    for(let i=0;i<entries;i++){
      if(dv.getUint32(pos,true)!==0x02014b50)throw Error('Invalid workbook directory.');
      const method=dv.getUint16(pos+10,true),size=dv.getUint32(pos+20,true),expanded=dv.getUint32(pos+24,true),nl=dv.getUint16(pos+28,true),extra=dv.getUint16(pos+30,true),comment=dv.getUint16(pos+32,true),offset=dv.getUint32(pos+42,true);
      const name=dec.decode(bytes.slice(pos+46,pos+46+nl));pos+=46+nl+extra+comment;
      if(expanded>8_000_000)throw Error('A worksheet is too large.');
      const start=offset+30+dv.getUint16(offset+26,true)+dv.getUint16(offset+28,true);
      files.set(name,{method,expanded,data:bytes.slice(start,start+size)});
    }
    async function xml(name){
      const e=files.get(name);if(!e)return null;
      let data=e.data;if(e.method===8){const reader=new Blob([data]).stream().pipeThrough(new DecompressionStream('deflate-raw')).getReader();const chunks=[];let total=0;while(true){const {value,done}=await reader.read();if(done)break;total+=value.length;if(total>8_000_000){await reader.cancel();throw Error('Expanded worksheet exceeds the size limit.');}chunks.push(value);}data=new Uint8Array(total);let at=0;for(const chunk of chunks){data.set(chunk,at);at+=chunk.length;}}else if(e.method!==0)throw Error('Unsupported workbook compression.');
      if(data.length!==e.expanded||data.length>8_000_000)throw Error('Invalid workbook entry.');
      const doc=new DOMParser().parseFromString(dec.decode(data),'application/xml');if(doc.querySelector('parsererror'))throw Error('Invalid workbook XML.');return doc;
    }
    const all=(node,tag)=>node?[...node.getElementsByTagNameNS('*',tag)]:[];
    const book=await xml('xl/workbook.xml'),rels=await xml('xl/_rels/workbook.xml.rels'),shared=await xml('xl/sharedStrings.xml');
    if(!book||!rels)throw Error('Only standard .xlsx workbooks are supported.');
    if(['1','true'].includes(all(book,'workbookPr')[0]?.getAttribute('date1904')))throw Error('Convert this 1904-date-system workbook to the standard 1900 system or CSV with ISO dates.');
    const strings=all(shared,'si').map(si=>all(si,'t').map(t=>t.textContent).join(''));
    const byId=new Map(all(rels,'Relationship').map(r=>[r.getAttribute('Id'),r.getAttribute('Target')]));
    const output=[];
    for(const sheet of all(book,'sheet')){
      const rel=sheet.getAttribute('r:id')||sheet.getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships','id');
      const target=byId.get(rel);if(!target)continue;
      const path=target.startsWith('/')?target.slice(1):'xl/'+target.replace(/^\.\//,'');
      const doc=await xml(path);if(!doc)continue;
      const rows=[];let last=0;
      for(const row of all(doc,'row')){
        const line=+row.getAttribute('r')||last+1;if(line>10000)throw Error('Worksheet row limit is 10,000.');
        while(last+1<line){rows.push([]);last++;}
        const cells=[];
        for(const c of all(row,'c')){
          const ref=c.getAttribute('r')||'A',letters=ref.match(/^[A-Z]+/)?.[0]||'A';let col=0;for(const l of letters)col=col*26+l.charCodeAt(0)-64;if(col>300)throw Error('Worksheet column limit is 300.');
          const type=c.getAttribute('t'),raw=all(c,'v')[0]?.textContent??'';
          cells[col-1]=type==='s'?(strings[+raw]??''):type==='inlineStr'?all(c,'t').map(t=>t.textContent).join(''):raw;
        }rows.push(Array.from(cells,v=>v??''));last=line;
      }output.push({name:sheet.getAttribute('name'),rows});
    }
    return output;
  }
  // The heading row is the one with the most column names BIMS knows; title and example rows may come before it.
  function headingRow(rows){
    const names=new Set(definitions.flatMap(f=>[normal(f.n),normal(f.l),...(aliases[f.n]||[])]));
    const known=rows.slice(0,15).map(row=>row.filter(label=>names.has(normal(label))).length),most=Math.max(0,...known);
    return {most,line:most>=2?known.indexOf(most)+1:1};
  }
  function displaySheets(){
    preview.hidden=true;page.querySelector('#mapping').innerHTML='';
    page.querySelector('#sheet').innerHTML='<div class="grid-form">'+H.fields([{n:'sheet',l:'Worksheet',t:'select',o:sheets.map(s=>s.name),req:1},{n:'header',l:'Header row number',t:'number',req:1}],{sheet:selected,header:headingRow(sheets.find(s=>s.name===selected).rows).line})+'</div><button class="btn" id="mapButton">Map columns</button>';
    page.querySelector('#mapButton').onclick=()=>readPeople();
    page.querySelector('#sheet').onchange=e=>{
      if(e.target.name==='sheet')page.querySelector('#sheet [name=header]').value=headingRow(sheets.find(s=>s.name===e.target.value)?.rows||[]).line;
      preview.hidden=true;page.querySelector('#mapping').innerHTML='';};
  }
  // Match the columns and list the people. The columns are only shown when something could not be matched.
  function readPeople(){
    issue.textContent='';mapColumns();
    const chosen=n=>page.querySelector('#mapping [name="map_'+n+'"]')?.value;
    const missing=definitions.filter(f=>['last','first','dob','purok'].includes(f.n)&&!chosen(f.n)).map(f=>f.l);
    if(issue.textContent)columns.open=true;
    else if(missing.length){columns.open=true;issue.textContent='These columns were not found: '+missing.join(', ')+'. Choose them below, then click Show the people.';}
    else{page.querySelector('#validate').click();if(!preview.hidden)preview.scrollIntoView({block:'start'});}
  }
  // Clearing the choice lets the same file be chosen again after it was corrected.
  file.onclick=()=>{file.value='';};
  file.onchange=async()=>{
    const loading=++revision;
    issue.textContent='';preview.hidden=true;columns.hidden=true;columns.open=false;page.querySelector('#sheet').innerHTML='';page.querySelector('#mapping').innerHTML='';
    try{const f=file.files[0];if(!f)return;if(f.size>4_000_000)throw Error('Use a workbook of 4 MB or less.');
      issue.textContent='Reading spreadsheet locally...';
      const loaded=f.name.toLowerCase().endsWith('.xlsx')?await workbook(await f.arrayBuffer()):[{name:'CSV',rows:csv(await f.text())}];
      if(loading!==revision)return;
      sheets=loaded;filename=f.name;issue.textContent='';
      if(!sheets.length)throw Error('No worksheets found.');selected=sheets.reduce((best,s)=>headingRow(s.rows).most>headingRow(best.rows).most?s:best).name;displaySheets();columns.hidden=false;readPeople();
    }catch(e){if(loading===revision)issue.textContent=e.message;}
  };
  const aliases={last:['lastname','surname','apelyido'],first:['firstname','givenname','pangalan'],middle:['middlename'],dob:['birthdate','dateofbirth','birthday'],purok:['purok','prk'],contact:['mobile','mobilenumber','contactnumber','cellphone'],house:['householdnumber','houseno','householdno']};
  const normal=s=>String(s??'').toLowerCase().replace(/[^a-z0-9]/g,'');
  const definitions=[{n:'source_record_id',l:'Legacy record ID'},...W.migrationReferences,...W.migrationDates,...fields];
  function mapColumns(){
    try{
      const opts=X.formData(page.querySelector('#sheet')),sheet=sheets.find(s=>s.name===opts.sheet),header=+opts.header;
      if(!sheet||!Number.isInteger(header)||header<1||!sheet.rows[header-1]?.some(Boolean))throw Error('Select a valid worksheet and header row.');
      selected=sheet.name;preview.hidden=true;const labels=sheet.rows[header-1].map((l,i)=>String(i+1)+' — '+(l||'Unnamed column'));
      const defs=definitions;
      const choices={};for(const f of defs){const i=sheet.rows[header-1].findIndex(l=>[normal(f.n),normal(f.l),...(aliases[f.n]||[])].includes(normal(l)));if(i>=0)choices['map_'+f.n]=labels[i];}
      page.querySelector('#mapping').innerHTML='<div class="workflow-stack"><h3>Column mapping</h3><div class="grid-form">'+H.fields([{n:'reference',l:'Stable source register / reference',req:1},{n:'defaultKind',l:'Default source type',t:'select',o:W.migrationKinds,req:1},{n:'defaultPurok',l:'Default purok for this sheet',t:'select',o:D.PUROKS},{n:'dateFormat',l:'Text date format',t:'select',o:['YYYY-MM-DD','MM/DD/YYYY','DD/MM/YYYY']}],{reference:filename+' / '+selected,dateFormat:'YYYY-MM-DD',defaultKind:W.migrationKinds[0]})+'</div><div class="grid-form">'+H.fields(defs.map(f=>({n:'map_'+f.n,l:f.l,t:'select',o:labels})),choices)+'</div><p class="small muted">Unmapped columns remain in the original source file; do not guess unknown values. Numeric Excel dates use the standard 1900 date system. IDs remain text. Optional household, family, dwelling and census references preserve source links for staff review.</p><div class="workflow-actions"><button type="button" class="btn" id="saveMapping">Download mapping template</button><label for="templateUpload">Load mapping template</label><input type="file" id="templateUpload" accept=".json"></div><button class="btn primary" id="validate">Show the people</button></div>';
      page.querySelector('#mapping').onchange=()=>{preview.hidden=true;};
      templates(defs,labels,sheet.rows[header-1]);
      page.querySelector('#validate').onclick=()=>validate(sheet,header,defs);
    }catch(e){issue.textContent=e.message;}
  }
  function date(value,format){
    if(/^\d+(\.0+)?$/.test(value)&&+value>=61&&+value<100000)return new Date(Date.UTC(1899,11,30)+ +value*86400000).toISOString().slice(0,10);
    if(format!=='YYYY-MM-DD'&&/^\d{1,2}[/-]\d{1,2}[/-]\d{4}$/.test(value)){let [a,b,y]=value.split(/[/-]/);if(format==='DD/MM/YYYY')[a,b]=[b,a];return y+'-'+a.padStart(2,'0')+'-'+b.padStart(2,'0');}return value;
  }
  function validate(sheet,header,defs){
    issue.textContent='';preview.hidden=true;
    const cfg=X.formData(page.querySelector('#mapping'));
    if(!cfg.reference.trim()){page.querySelector('#columns').open=true;issue.textContent='Enter a stable source reference.';return;}
    const mapped=defs.filter(f=>cfg['map_'+f.n]);
    const columns=mapped.map(f=>cfg['map_'+f.n]);
    if(!columns.length||new Set(columns).size!==columns.length){page.querySelector('#columns').open=true;issue.textContent='Map at least one column. Each column may map to only one field.';return;}
    const state=W.read(), seen=W.migrationKey(state);
    const residents=W.matchIndex(D.residents),pending=W.matchIndex(state.requests.filter(W.decisionQueue),row=>row.values);
    const rows=sheet.rows.slice(header).map((row,i)=>({row,line:header+i+1})).filter(x=>x.row.some(v=>String(v??'').trim()));
    if(rows.length>500){issue.textContent='This file has '+rows.length+' people. Import up to 500 at a time.';return;}
    if(!rows.length){issue.textContent='This file has no people yet. Type them below the headings, save the file and choose it again.';return;}
    const used=new Set(columns.map(c=>parseInt(c,10)-1)),ignored=sheet.rows[header-1].filter((label,i)=>String(label).trim()&&!used.has(i)&&rows.some(({row})=>String(row[i]??'').trim()));
    const mappedRows=rows.map(({row,line})=>{
      const raw=Object.fromEntries(mapped.map(f=>[f.n,String(row[parseInt(cfg['map_'+f.n],10)-1]??'')]));
      const values=Object.fromEntries(Object.entries(raw).map(([name,v])=>[name,v.trim()]));
      values.source_reference=cfg.reference.trim();values.source_record_id=values.source_record_id||'row-'+line;
      values.source_kind=values.source_kind||cfg.defaultKind;
      values.purok=(values.purok||cfg.defaultPurok||'').toUpperCase().replace(/\s+/g,'');
      for(const f of mapped.filter(f=>f.t==='date')) values[f.n]=date(values[f.n],cfg.dateFormat);
      const {issues,reference,sourceRecord,year}=W.prepareMigration(values);
      if(!issues.length&&seen(reference,sourceRecord,year))issues.push('Already imported from a file with this name, or its record ID is repeated.');
      return {values,raw,line,errors:issues,year,kind:values.source_kind,purok:values.purok,name:U.fullName(values),matches:residents.count(values)+pending.count(values),voterReview:W.voterReviewNeeded(values)};
    });
    const valid=mappedRows.filter(r=>!r.errors.length);
    const asOf=W.philippineToday();
    const displayRows=mappedRows.map(({values,raw,...row})=>
      X.canIdentifyResident(values,false,asOf)?row:{...row,name:'Restricted'});
    const people=n=>n+(n===1?' person':' people'),wrong=mappedRows.length-valid.length,matches=valid.filter(r=>r.matches).length;
    preview.hidden=false;
    preview.innerHTML='<div class="panel-h"><div><h2>'+people(valid.length)+' can be imported</h2><p>'+[wrong?people(wrong)+' cannot be imported yet. See the Result column, correct your file and choose it again.':'',matches?people(matches)+' may already be in BIMS. The reviewer checks this before approval.':''].filter(Boolean).join(' ')+'</p></div><button type="button" class="btn" data-migration-print>View printable list</button><button class="btn primary" id="stage" '+(!valid.length?'disabled':'')+'>Import '+(valid.length?people(valid.length):'')+'</button></div><div class="panel-b workflow-stack">'+(ignored.length?'<div class="notice warn"><span><b>Not included:</b> '+(ignored.length===1?'this column was':'these columns were')+' not matched: '+H.value(ignored.join(', '))+'. Choose where '+(ignored.length===1?'it belongs':'they belong')+' under Check or change the columns.</span></div>':'')+'<div id="migrationRows"></div></div>';
    const validationRoot=preview.querySelector('#migrationRows');
    const validationTable=X.table(validationRoot,{rows:displayRows,tools:'<button type="button" class="btn sm" data-record-scope="page">Print current page</button>',sort:'line',pageSize:15,keys:['name','line','kind','year','purok'],cols:[
      {k:'name',l:'Name',lead:true},{k:'purok',l:'Purok'},{k:'line',l:'Row in the file'},
      ...(mappedRows.some(r=>r.year||r.kind!==W.migrationKinds[0])?[{k:'kind',l:'Source',r:r=>H.value(r.kind+(r.year?' / '+r.year:''))}]:[]),
      {k:'result',l:'Result',sort:false,r:r=>H.value(r.errors.join(' ')||(r.matches?'Possible match - review required':'Ready to import'))+(r.voterReview?'<br><small>Review voter source</small>':'')}
    ]});

    const totals=[['Rows validated',mappedRows.length],['Valid',valid.length],['Require correction',mappedRows.length-valid.length],
      ['Possible matches',valid.filter(row=>row.matches).length]];
    const listing={title:'Migration validation report',filename:'bims-migration-validation',
      allowed:()=>X.can('migration')&&!preview.hidden&&validationRoot.isConnected,
      metadata:[['Worksheet',sheet.name],['State','Validation results'],...totals],
      section:'Validation outcomes',columns:['Source row','Source type','Year','Purok','Validation result'],widths:[1,2,1,1,5],
      row:r=>[r.line,W.migrationKinds.includes(r.kind)?r.kind:'Not classified',
        r.year>0&&r.year<=Number(asOf.slice(0,4))?r.year:'',D.PUROKS.includes(r.purok)?r.purok:'',
        r.errors.join(' ')||(r.matches?'Possible match - review required':'Ready to import')]};
    H.bindListing(validationRoot,validationTable,listing);
    preview.querySelector('[data-migration-print]').onclick=()=>H.openListing(validationTable,'all',listing);
    preview.querySelector('#stage').onclick=()=>{
      try {
        if(preview.hidden) return;
        const result=W.stageImport(valid,filename,'Spreadsheet',sheet.name);
        preview.querySelector('#stage').disabled=true;
        const left=mappedRows.length-result.count,rows=n=>n+(n===1?' row':' rows');
        issue.textContent=result.count?'':'No rows were imported. They were already imported before.';
        if(result.count)preview.querySelector('.panel-h').insertAdjacentHTML('afterend','<div class="panel-b" role="status"><div class="notice'+(left?' warn':'')+'">'+X.icon(left?'triangle-alert':'circle-check')+'<span><b>'+
          rows(result.count)+' imported.</b> Find the file under Migration batches below and click Review batch.'+
          (left?'<br>'+rows(left)+(left===1?' was':' were')+' not imported. See the Result column, correct your file and import it again; rows already imported are skipped.':'')+'</span></div></div>');
        X.paint();
        history();
      }catch(e){issue.textContent=e.message;}
    };
  }
  function templates(defs,labels,header){
    const mapping=page.querySelector('#mapping'), upload=mapping.querySelector('#templateUpload');
    const signature=JSON.stringify(header.map(normal));
    const checksum=async()=>Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',new TextEncoder().encode(signature))),byte=>byte.toString(16).padStart(2,'0')).join('');
    const read=()=>{const data=X.formData(mapping);return Object.fromEntries(defs.map(({n})=>[n,parseInt(data['map_'+n],10)||0]));};
    mapping.querySelector('#saveMapping').onclick=async()=>{
      try {
        const template={version:1,headerHash:await checksum(),columns:read()};
        await X.saveFile(new Blob([JSON.stringify(template,null,2)],{type:'application/json'}),'bims-column-mapping.json');
      }catch(e){issue.textContent=e.message;}
    };
    upload.onchange=async()=>{
      try {
        const templateFile=upload.files[0];
        if(!templateFile)return;
        if(templateFile.size>20_000)throw Error('Choose a small BIMS column mapping template.');
        const template=JSON.parse(await templateFile.text());
        if(template.version!==1||template.headerHash!==await checksum()||!template.columns||typeof template.columns!=='object'||
            Object.entries(template.columns).some(([key,n])=>!defs.some(f=>f.n===key)||!Number.isInteger(n)||n<0||n>labels.length))throw Error('This template does not match the selected column headers.');
        if(!upload.isConnected)return;
        for(const {n} of defs) {
          const input=mapping.querySelector('[name="map_'+n+'"]');
          input.value=labels[template.columns[n]-1]||'';
          input.dispatchEvent(new Event('change',{bubbles:true}));
        }
        issue.textContent='Mapping loaded. Review the selected columns and validate the rows.';
      }catch(e){if(upload.isConnected)issue.textContent=e.message;}
    };
  }
  function paper(){
    const m=X.modal({title:'Encode handwritten record',size:'lg',body:'<div class="grid-form">'+H.fields([{n:'source_reference',l:'Original register / paper page reference',req:1},{n:'source_record_id',l:'Original row or record ID',req:1},...W.migrationReferences,...W.migrationDates])+'</div>'+H.form(W.staffGroups)+'<p class="workflow-issue" data-issue></p>',foot:'<button class="btn" data-close>Cancel</button><button class="btn primary" id="stagePaper">Stage for review</button>'});
    H.conditional(m.el,fields);
    m.$('#stagePaper').onclick=()=>{try{const v=H.extract(m.el);W.check(v,[{n:'source_reference',l:'Original register / paper page reference',req:1},{n:'source_record_id',l:'Original record ID',req:1}]);const result=W.stageImport([{line:1,values:v}],'Paper register','Paper');if(!result.count)throw Error('This source record has already been staged.');m.close();history();X.toast('Paper record staged');}catch(e){H.issue(m.el,e);}};
  }
  function approveBatch(batch){
    const eligible=W.eligibleMigrationLinks(batch);
    const asOf=W.philippineToday();
    const visible=eligible.filter(item=>X.canIdentifyResident(item.values,false,asOf)&&X.canIdentifyResident(U.byId[item.verificationTargetId],false,asOf));
    const options=visible.map(item=>'<label class="check"><input type="checkbox" value="'+X.esc(item.id)+'" data-batch-row><span>'+H.value(U.fullName(item.values)+' / '+item.verificationTargetId+' / '+item.id)+'</span></label>').join('');
    const pending=eligible.length>visible.length?'<p class="notice">Some reviewed links require an authorized reviewer and remain pending.</p>':'';
    const m=X.modal({title:'Approve reviewed links',size:'lg',body:'<p class="muted">Choose up to 50 verified links. Approval keeps current resident fields unchanged.</p>'+pending+'<div class="workflow-stack">'+options+'</div>'+H.fields([{n:'reason',l:'Batch review reason',t:'textarea',req:1},{n:'confirmed',l:'Confirm these verified links',t:'check'}])+'<p class="workflow-issue" data-issue role="alert"></p>',foot:'<button class="btn" data-close>Cancel</button><button class="btn primary" id="approveBatch"'+(visible.length?'':' disabled')+'>Approve selected links</button>'});
    m.$('#approveBatch').onclick=()=>{try {
      const count=W.approveMigrationLinks(batch,m.$$('[data-batch-row]:checked').map(row=>row.value),H.extract(m.el));
      m.close();history();X.toast(count+' verified links approved');
    }catch(e){H.issue(m.el,e);}};
  }
  function undoBatch(batch){
    let plan;
    try{plan=BIMS.api.previewImportUndo(batch.id);}catch(e){X.toast('Import not undone',e.message,'err');return;}
    const count=(n,one,many)=>n+' '+(n===1?one:many);
    const reasons=new Map();
    for(const {reason,line} of plan.keep)reasons.set(reason,[...(reasons.get(reason)||[]),line]);
    const kept=plan.keep.length?'<div class="notice warn"><span><b>'+count(plan.keep.length,'row stays','rows stay')+'</b><br>'+[...reasons].map(([reason,lines])=>H.value(reason+' (source '+(lines.length===1?'row ':'rows ')+lines.slice(0,12).map(line=>line??'?').join(', ')+(lines.length>12?' and '+(lines.length-12)+' more':'')+')')).join('<br>')+'</span></div>':'';
    const m=X.modal({title:'Undo this import?',body:'<div class="workflow-stack"><p><b>'+H.value(batch.filename)+'</b></p>'+
      (plan.undo.length?'<ul style="margin:0;padding-left:20px"><li>'+count(plan.undo.length,'row is','rows are')+' taken back.</li>'+(plan.residents.length?'<li>'+count(plan.residents.length,'resident','residents')+' made by this import '+(plan.residents.length===1?'is':'are')+' archived.</li>':'')+'<li>Nothing is erased, and the file can be imported again.</li></ul>':'<p>Nothing in this import can be undone.</p>')+kept+
      (plan.undo.length?'<div>'+H.fields([{n:'reason',l:'Reason',t:'textarea',req:1}])+'</div>':'')+'<p class="workflow-issue" data-issue role="alert"></p></div>',
      foot:'<button class="btn" data-close>Cancel</button>'+(plan.undo.length?'<button class="btn danger" id="undoImport">Undo import</button>':'')});
    m.$('#undoImport')?.addEventListener('click',()=>{
      const button=m.$('#undoImport');button.disabled=true;
      try{
        const done=BIMS.api.undoImport(batch.id,{reason:H.extract(m.el).reason||'',rows:plan.undo.length});
        m.close();BIMS.api.shared.refresh(true);W.applyRecords();preview.hidden=true;history();
        X.toast('Import undone',count(done.rows,'row','rows')+' taken back'+(done.kept?', '+done.kept+' kept':'')+'.');
      }catch(e){button.disabled=false;H.issue(m.el,e);}
    });
  }
  function history(){
    const state=W.read(), totals=new Map();
    for(const {source,status,importUndone} of state.requests){
      if(!source.batch) continue;
      const counts=totals.get(source.batch)||{total:0,approved:0,pending:0,returned:0,undone:0};
      counts.total++;
      if(importUndone){counts.undone++;totals.set(source.batch,counts);continue;}
      counts.approved+=Number(status==='Approved');counts.pending+=Number(status==='Pending Review');
      counts.returned+=Number(['Needs Correction','Rejected','On Hold'].includes(status));totals.set(source.batch,counts);
    }
    const root=page.querySelector('#history');
    root.innerHTML='<div class="panel-h"><div><h2>Migration batches</h2><p>Reconcile returned or held records in the batch review. Revalidating the same source skips previously staged IDs.</p></div><button type="button" class="btn" data-batch-print>View printable batch summary</button></div><div class="list">'+(state.batches.map(b=>{
      const rows=totals.get(b.id)||{total:0,approved:0,pending:0,returned:0,undone:0};
      return '<div class="list-item"><span class="body"><b>'+H.value(b.filename+' / '+(b.sheet||b.sourceType))+'</b><br><small>'+H.value(b.id)+' / '+rows.total+' staged / '+rows.approved+' approved / '+rows.pending+' pending / '+rows.returned+' held, returned or rejected'+(rows.undone?' / <b>'+rows.undone+' undone</b>':'')+'</small></span><div class="workflow-actions"><a class="btn sm" href="submissions.html?batch='+encodeURIComponent(b.id)+'">Review batch</a>'+(X.can('review-resident')&&rows.pending?'<button class="btn sm" type="button" data-batch="'+X.esc(b.id)+'">Approve reviewed links</button>':'')+(X.can('review-resident')&&rows.total>rows.undone?'<button class="btn sm" type="button" data-undo="'+X.esc(b.id)+'">Undo import</button>':'')+'</div></div>';
    }).join('')||'<p class="panel-b muted">No migration batches.</p>')+'</div>';

    root.querySelector('[data-batch-print]').onclick=()=>{
      H.openPrintable({title:'Migration batch summary',filename:'bims-migration-batches',landscape:true,
        metadata:[['Status','Current review summary'],['Batches',state.batches.length]],
        sections:[{title:'Staged batch totals',columns:['Batch reference','Staged','Approved','Pending','Held, returned or rejected'],
          rows:state.batches.map(b=>{const counts=totals.get(b.id);return [b.id,counts?.total||0,counts?.approved||0,counts?.pending||0,counts?.returned||0];})}]},()=>X.can('migration'));
    };
    root.querySelectorAll('[data-undo]').forEach(button=>button.onclick=()=>undoBatch(state.batches.find(b=>b.id===button.dataset.undo)));
    root.querySelectorAll('[data-batch]').forEach(button=>button.onclick=()=>W.eligibleMigrationLinks(button.dataset.batch).length?approveBatch(button.dataset.batch):X.toast('No eligible links. Save identity, residency and duplicate checks against an existing ID first.'));
  }
  document.querySelector('#paper').onclick=paper;history();X.paint();
})();

