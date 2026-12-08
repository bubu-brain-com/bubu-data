#!/usr/bin/env python3
"""Read-only MCP health check. The credential is prompted, never printed or persisted."""
import getpass,json,sys,urllib.request,urllib.error,urllib.parse
if len(sys.argv)!=2:raise SystemExit('Usage: python tools/check_mcp.py https://your-data-host/mcp.php')
endpoint=sys.argv[1]
parts=urllib.parse.urlsplit(endpoint)
if parts.scheme!='https' or parts.query or parts.fragment or parts.username:raise SystemExit('Plain HTTPS endpoint URL required; no credentials or query string.')
token=getpass.getpass('DEV Bearer token (hidden): ').strip()
headers={'Content-Type':'application/json','Accept':'application/json, text/event-stream','Authorization':'Bearer '+token,'MCP-Protocol-Version':'2025-06-18'}
results=[]

class NoRedirect(urllib.request.HTTPRedirectHandler):
 def redirect_request(self,*args,**kwargs):return None

# Do not forward the credential to a URL supplied by an HTTP redirect.
opener=urllib.request.build_opener(NoRedirect())
def request(url,body=None,auth=True):
 h=dict(headers) if body is not None else {'Accept':'application/json','Cache-Control':'no-cache'}
 if not auth:h.pop('Authorization',None)
 req=urllib.request.Request(url,data=json.dumps(body).encode() if body is not None else None,headers=h)
 try:
  try:r=opener.open(req,timeout=15)
  except urllib.error.HTTPError as error:r=error
  data=r.read(131072);status=r.status;typ=r.headers.get('Content-Type','');r.close()
  try:parsed=json.loads(data) if data else None
  except Exception:parsed=None
  return status,typ,parsed,len(data)
 except Exception as error:return None,'',None,0
for name,payload,expected in [
 ('initialize',{'jsonrpc':'2.0','id':1,'method':'initialize','params':{'protocolVersion':'2025-06-18','capabilities':{},'clientInfo':{'name':'BUBU-readonly-check','version':'2.3.7'}}},200),
 ('initialized',{'jsonrpc':'2.0','method':'notifications/initialized'},202),
 ('tools/list',{'jsonrpc':'2.0','id':2,'method':'tools/list','params':{}},200),
 ('ping',{'jsonrpc':'2.0','id':3,'method':'ping'},200)]:
 status,typ,data,size=request(endpoint,payload)
 ok=status==expected and (size==0 if expected==202 else isinstance(data,dict) and isinstance(data.get('result'),dict))
 row={'check':name,'status':status,'expected':expected,'pass':ok,'content_type':typ}
 if name=='initialize' and isinstance(data,dict) and isinstance(data.get('result'),dict):row['server_version']=data['result'].get('serverInfo',{}).get('version')
 if name=='tools/list' and isinstance(data,dict) and isinstance(data.get('result'),dict):row['tool_names']=[t.get('name') for t in data['result'].get('tools',[])]
 results.append(row)
status,typ,data,size=request(endpoint,{'jsonrpc':'2.0','id':4,'method':'ping'},auth=False)
results.append({'check':'unauthenticated','status':status,'expected':401,'pass':status==401})
origin=urllib.parse.urlunsplit((*urllib.parse.urlsplit(endpoint)[:2],'','',''))
for path in ['/.well-known/oauth-protected-resource/mcp.php','/.well-known/oauth-authorization-server']:
 status,typ,data,size=request(origin+path)
 results.append({'check':path,'status':status,'expected':200,'pass':status==200 and isinstance(data,dict)})
print(json.dumps(results,ensure_ascii=False,indent=2))
raise SystemExit(0 if all(r['pass'] for r in results) else 1)
