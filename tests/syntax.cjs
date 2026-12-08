const fs=require('fs'),path=require('path'),vm=require('vm');
const Parser=require('php-parser'),css=require('css-tree');
const parser=new Parser.Engine({parser:{suppressErrors:false}});
function files(dir){return fs.readdirSync(dir,{withFileTypes:true}).flatMap(e=>e.isDirectory()?files(path.join(dir,e.name)):[path.join(dir,e.name)]);}
const results=[];
for(const file of files('bubu-data')){
 const ext=path.extname(file),text=['.php','.js','.css','.json'].includes(ext)?fs.readFileSync(file,'utf8'):null;
 if(ext==='.php')parser.parseCode(text,file);
 else if(ext==='.js')new vm.Script(text,{filename:file});
 else if(ext==='.css')css.parse(text,{onParseError:e=>{throw e;}});
 else if(ext==='.json')JSON.parse(text);
 else continue;
 results.push({file:file.replaceAll('\\','/'),status:'pass'});
}
fs.writeFileSync('qa-syntax-results.json',JSON.stringify(results,null,2));
console.log(`Parsed ${results.length} current PHP, JavaScript, CSS and JSON files.`);
