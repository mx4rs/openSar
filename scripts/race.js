async function syntheticRace() {
  if (location.origin !== 'http://localhost:8888' || !window.sarConfig) throw Error('Fresh fixture required');
  const {api, nonce} = window.sarConfig;
  const post = async (path, body = {}, key = crypto.randomUUID()) => {
    const response = await fetch(api + path, {method:'POST', headers:{'X-WP-Nonce':nonce,'Content-Type':'application/json','Idempotency-Key':key},body:JSON.stringify(body)});
    const {id,code} = await response.json();
    return {status:response.status,id,code};
  };
  const create = async (...args) => {
    const {status,id,code} = await post(...args);
    if (!id || status !== 201) throw Error(args[0]+' '+status+' '+code);
    return id;
  };
  const key = crypto.randomUUID();
  const report = {missing_name:'Synthetic Race',applicant_name:'Fixture',applicant_phone:'00000',circumstances:'Demo'};
  const [a,b] = await Promise.all([1,2].map(()=>create('applications',report,key)));
  if (a !== b) throw Error('duplicate');
  const search = 'searches/'+await create('applications/'+a+'/convert-to-search');
  const volunteer_id = await create('volunteers',{full_name:'Synthetic',callsign:'Test'});
  const member = await create(search+'/registrations',{volunteer_id});
  const group_id = await create(search+'/groups',{callsign:'Fixture',leader_registration_id:member,registration_ids:[member]});
  const task = await create(search+'/tasks',{title:'Synthetic task'});
  const race = async (path,body) => (await Promise.all([1,2].map(()=>post(path,body)))).map(r=>r.status).sort();
  return [await race('tasks/'+task+'/assign',{group_id}),await race('groups/'+group_id+'/depart'),await race('groups/'+group_id+'/return')];
}
