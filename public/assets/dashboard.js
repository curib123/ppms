'use strict';
document.addEventListener('DOMContentLoaded',() => {
    const source=document.getElementById('dashboard-data');
    if(!source || typeof Chart==='undefined')return;
    let data;try{data=JSON.parse(source.textContent);}catch{return;}
    const charts=[];
    // Latest inspection result per lot. Not inspected is neutral on purpose: it is not a pass and not a problem.
    const qualityColors={not_inspected:'#aaaab5',pending:'#656571',passed:'#4a7fb5',failed:'#b42332'};
    const qualityLabel=status=>({not_inspected:'Not inspected',pending:'Pending',passed:'Passed',failed:'Failed'}[status]||status.charAt(0).toUpperCase()+status.slice(1));
    const theme=()=>{
        const css=getComputedStyle(document.documentElement);
        return {ink:css.getPropertyValue('--muted').trim(),line:css.getPropertyValue('--line').trim(),panel:css.getPropertyValue('--panel').trim()};
    };
    const options=(extra={})=>{
        const t=theme();return {
            responsive:true,maintainAspectRatio:false,animation:matchMedia('(prefers-reduced-motion: reduce)').matches?false:{duration:350},
            plugins:{legend:{display:false},tooltip:{backgroundColor:'#24252b',titleFont:{size:12},bodyFont:{size:12},padding:12,displayColors:false}},
            scales:{x:{grid:{display:false},ticks:{color:t.ink,font:{size:11},maxRotation:0,autoSkip:true,maxTicksLimit:7},border:{display:false}},y:{beginAtZero:true,ticks:{color:t.ink,font:{size:11},precision:0,maxTicksLimit:5},grid:{color:t.line,drawTicks:false},border:{display:false}}},
            ...extra
        };
    };
    const showEmpty=(id,empty)=>{
        const canvas=document.getElementById(id),message=document.querySelector('[data-chart-empty="'+id+'"]');
        if(message)message.hidden=!empty;
        if(canvas)canvas.parentElement.hidden=empty;
    };
    const days=data.days||[];const total=days.reduce((sum,day)=>sum+Number(day.records||0),0);
    showEmpty('production-chart',!total);
    if(days.length&&total) charts.push(new Chart(document.getElementById('production-chart'),{
        type:'line',data:{labels:days.map(day=>new Date(day.date+'T12:00:00').toLocaleDateString('en',{month:'short',day:'numeric'})),datasets:[{label:'Official records',data:days.map(day=>Number(day.records)),borderColor:'#b42332',backgroundColor:'#b4233214',fill:true,tension:.28,borderWidth:2,pointRadius:3,pointHoverRadius:5,pointBackgroundColor:'#b42332'}]},options:options()
    }));
    const quality=data.quality||[];const lotCount=quality.reduce((sum,item)=>sum+Number(item.lots||0),0);
    showEmpty('quality-chart',!lotCount);
    if(lotCount)charts.push(new Chart(document.getElementById('quality-chart'),{
        type:'doughnut',data:{labels:quality.map(item=>qualityLabel(item.status)),datasets:[{data:quality.map(item=>Number(item.lots)),backgroundColor:quality.map(item=>qualityColors[item.status]||'#656571'),borderColor:theme().panel,borderWidth:4,hoverOffset:4}]},options:options({cutout:'76%',scales:{}})
    }));
    const legend=document.getElementById('quality-legend');
    quality.forEach(item=>{
        const row=PPMS.create('div',null,'legend-item'),swatch=PPMS.create('span',null,'legend-swatch');swatch.style.backgroundColor=qualityColors[item.status]||'#656571';
        row.append(swatch,PPMS.create('span',qualityLabel(item.status)),PPMS.create('strong',Number(item.lots).toLocaleString()));legend.append(row);
    });
    const departments=data.departments||[];showEmpty('department-chart',!departments.some(item=>Number(item.records)>0));
    if(departments.some(item=>Number(item.records)>0))charts.push(new Chart(document.getElementById('department-chart'),{
        type:'bar',data:{labels:departments.map(item=>item.name),datasets:[{label:'Official records',data:departments.map(item=>Number(item.records)),backgroundColor:'#b42332',borderRadius:4,maxBarThickness:22}]},options:options({indexAxis:'y',scales:{x:{beginAtZero:true,ticks:{color:theme().ink,font:{size:11},precision:0},grid:{color:theme().line},border:{display:false}},y:{ticks:{color:theme().ink,font:{size:11}},grid:{display:false},border:{display:false}}}})
    }));
    document.addEventListener('ppms:theme',()=>{
        const t=theme();charts.forEach(chart=>{
            for(const scale of Object.values(chart.options.scales||{})){if(scale.ticks)scale.ticks.color=t.ink;if(scale.grid?.display!==false)scale.grid.color=t.line;}
            if(chart.config.type==='doughnut')chart.data.datasets[0].borderColor=t.panel;
            chart.update('none');
        });
    });
});
