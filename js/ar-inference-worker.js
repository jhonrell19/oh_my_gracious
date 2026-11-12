'use strict';
// Only the CPU backend uses this worker. The fixed-size model is unchanged.
const base='https://cdn.jsdelivr.net/npm/onnxruntime-web@1.20.1/dist/';
let session, input;
self.onmessage=async ({data})=>{
  let tensor, output;
  try {
    if(data.kind==='init'){
      importScripts(base+'ort.min.js');
      ort.env.wasm.wasmPaths=base;
      ort.env.wasm.numThreads=1;
      session=await ort.InferenceSession.create(data.model,{executionProviders:['wasm'],graphOptimizationLevel:'all'});
      self.postMessage({ok:true});return;
    }
    const plane=768*768, rgba=data.rgba;
    if(!rgba||rgba.length!==4*plane)throw new Error('Unexpected frame dimensions');
    input??=new Float32Array(3*plane);
    for(let p=0,i=0;p<plane;p++,i+=4){input[p]=rgba[i]/255;input[p+plane]=rgba[i+1]/255;input[p+2*plane]=rgba[i+2]/255;}
    tensor=new ort.Tensor('float32',input,[1,3,768,768]);
    output=await session.run({[session.inputNames[0]]:tensor});
    const values=Object.values(output).map(t=>({dims:t.dims,data:new Float32Array(t.data)}));
    self.postMessage({values},values.map(v=>v.data.buffer));
  } catch(e){self.postMessage({error:String(e.message||e)});}
  finally{tensor?.dispose?.();if(output)Object.values(output).forEach(t=>t.dispose?.());}
};
